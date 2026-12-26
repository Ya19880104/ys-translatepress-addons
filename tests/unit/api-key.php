<?php
/**
 * 單元測試：AI 供應商的 API 金鑰加密保存（存、讀、升級時把舊的明文加密一次、解不開時請店家重新輸入）
 *
 * 執行：php tests/unit/api-key.php
 *
 * 同一個程序只能有一把 AUTH_KEY，換過金鑰的情況用另一把金鑰加密的封包代替。
 *
 * @package YangSheep\TPAddons\Tests
 */

namespace YangSheep\TPAddons\Support {
    /** 模擬主機缺 OpenSSL 擴充 */
    function function_exists( string $name ): bool {
        return ! ( ( $GLOBALS['ystp_no_openssl'] ?? false ) && str_starts_with( $name, 'openssl_' ) ) && \function_exists( $name );
    }
}

namespace {
    require __DIR__ . '/support/bootstrap.php';

    use YangSheep\TPAddons\Admin\YSTPAddonsAjaxHandler;
    use YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo as Repo;
    use YangSheep\TPAddons\Modules\AiTranslate\Providers\YSTPAddonsProviderFactory;
    use YangSheep\TPAddons\Support\YSTPAddonsModules;
    use YangSheep\TPAddons\Support\YSTPAddonsSecret as Secret;
    use YangSheep\TPAddons\YSTPAddonsPlugin;

    define( 'AUTH_KEY', 'unit-test-auth-key' );

    class YSTP_Sent extends Exception {
        public array $response;
        public function __construct( bool $success, $data, int $status ) {
            parent::__construct( 'sent' );
            $this->response = [ $success, $data, $status ];
        }
    }
    function check_ajax_referer( $action, $arg, $stop ) { return 'ys_tp_nonce' === $action && 'good' === ( $_POST[ $arg ] ?? '' ); }
    function absint( $n ) { return abs( (int) $n ); }
    function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
    function wp_send_json_success( $data = null, $status = 200 ) { throw new YSTP_Sent( true, $data, $status ); }
    function wp_send_json_error( $data = null, $status = 200 ) { throw new YSTP_Sent( false, $data, $status ); }
    function esc_html_e( $s, $d = 'default' ) { echo esc_html( $s ); }
    function esc_attr_e( $s, $d = 'default' ) { echo esc_attr( $s ); }
    function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
    function selected( $a, $b = true ) { echo (string) $a === (string) $b ? ' selected="selected"' : ''; }
    function checked( $a, $b = true ) { echo (string) $a === (string) $b ? ' checked="checked"' : ''; }

    /** 設定表：比照資料庫的 INSERT … ON DUPLICATE KEY UPDATE、依條件更新 */
    class YSTP_SettingsDb {
        public string $prefix     = 'wp_';
        public string $last_error = '';
        /** @var array<string, string> */
        public array $rows = [];
        /** @var callable|null 更新之前插進來的另一個請求 */
        public $before_update = null;
        public bool $fail     = false;
        private array $values = [];
        public function prepare( $sql, ...$values ) { $this->values = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values; return $sql; }
        public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
        public function get_var( $sql ) { return str_contains( $sql, 'setting_val' ) ? $this->rows[ $this->values[0] ] ?? null : null; }
        public function get_results( $sql ) {
            $start = stripslashes( rtrim( (string) ( $this->values[0] ?? '' ), '%' ) );
            $out   = [];
            foreach ( str_contains( $sql, 'ys_tp_settings' ) ? $this->rows : [] as $key => $value ) {
                if ( str_starts_with( $key, $start ) ) {
                    $out[] = (object) [ 'setting_key' => $key, 'setting_val' => $value ];
                }
            }
            return $out;
        }
        public function get_col( $sql ) { return []; }
        public function query( $sql ) {
            if ( $this->fail ) {
                return false;
            }
            $this->rows[ $this->values[0] ] = (string) $this->values[1];
            return 1;
        }
        public function update( $table, $data, $where, $f = null, $wf = null ) {
            if ( null !== $this->before_update ) {
                ( $this->before_update )();
            }
            if ( ( $this->rows[ $where['setting_key'] ] ?? null ) !== $where['setting_val'] ) {
                return 0;
            }
            $this->rows[ $where['setting_key'] ] = $data['setting_val'];
            return 1;
        }
        public function get_charset_collate() { return ''; }
    }

    /** 換一個請求：清掉設定的記憶體快取 */
    $db   = static function ( array $rows ): YSTP_SettingsDb {
        $GLOBALS['wpdb']            = new YSTP_SettingsDb();
        $GLOBALS['wpdb']->rows      = $rows;
        $GLOBALS['ystp_no_openssl'] = false;
        Repo::flush_cache();
        return $GLOBALS['wpdb'];
    };
    $save = static function ( array $settings ): array {
        ystp_request( 'zh_TW', '/wp-admin/admin-ajax.php' );
        $GLOBALS['ystp_caps'] = [ 'manage_options' ];
        $_POST                = [ 'nonce' => 'good', 'settings' => $settings ];
        new YSTPAddonsAjaxHandler();
        Repo::flush_cache();
        try {
            do_action( 'wp_ajax_ys_tp_save_settings' );
        } catch ( YSTP_Sent $e ) {
            return $e->response;
        }
        return [ '沒有回應' ];
    };
    /** 供應商拿到的金鑰 */
    $used = static function (): string {
        Repo::flush_cache();
        $provider = YSTPAddonsProviderFactory::from_settings();
        return (string) ( new ReflectionProperty( $provider, 'api_key' ) )->getValue( $provider );
    };
    /** 用另一把金鑰加密的封包：網站換過 AUTH_KEY 的樣子 */
    $other = static function ( string $plain ): string {
        $iv     = random_bytes( 12 );
        $tag    = '';
        $sealed = openssl_encrypt( $plain, 'aes-256-gcm', hash( 'sha256', 'another-auth-key', true ), OPENSSL_RAW_DATA, $iv, $tag );
        return 'ys1:' . base64_encode( $iv . $tag . $sealed );
    };
    $key = 'unit-' . str_repeat( 'k', 12 ) . '-9876';

    echo "== 1. 封包 ==\n";
    $one = Secret::seal( $key );
    t( '看不出原本的金鑰，也不是每次相同', str_starts_with( $one, 'ys1:' ) && ! str_contains( $one, '9876' ) && $one !== Secret::seal( $key ) );
    same( '解得回來', Secret::open( $one ), $key );
    same( '空的照存空的', [ Secret::seal( '' ), Secret::open( '' ) ], [ '', '' ] );
    same( '還沒加密的舊值照原值', Secret::open( $key ), $key );
    same( '別的金鑰加密的、改過的、斷掉的：當成沒有', [ Secret::open( $other( $key ) ), Secret::open( substr( $one, 0, -6 ) . 'AAAA==' ), Secret::open( 'ys1:' ), Secret::open( 'ys1:????' ) ], [ '', '', '', '' ] );
    $core = $GLOBALS['ystp_args']['core'] . '/src/Utils/YSCrypto.php';
    if ( is_file( $core ) ) {
        require_once $core;
        same( '和 YS CART 是同一種封包：兩邊互相解得開', [ \YangSheep\Ecommerce\Utils\YSCrypto::open_secret( $one ), Secret::open( \YangSheep\Ecommerce\Utils\YSCrypto::seal_secret( $key ) ) ], [ $key, $key ] );
    }

    echo "\n== 2. 儲存設定 ==\n";
    $wpdb = $db( [ 'ai_provider' => 'openai' ] );
    same( '存金鑰', $save( [ 'ai_provider' => 'openai', 'ai_key_openai' => " {$key} ", 'ai_model_openai' => 'gpt-4o-mini' ] ), [ true, [ 'message' => '已儲存' ], 200 ] );
    t( '資料表裡是封包，其他設定照原樣', str_starts_with( $wpdb->rows['ai_key_openai'], 'ys1:' ) && 'gpt-4o-mini' === $wpdb->rows['ai_model_openai'] && ! str_contains( json_encode( $wpdb->rows ), $key ) );
    same( '供應商拿到的是原本的金鑰', $used(), $key );
    $before = $wpdb->rows['ai_key_openai'];
    $save( [ 'ai_key_openai' => ' ', 'ai_model_openai' => 'gpt-4.1' ] );
    same( '金鑰留空：保留原本的', $wpdb->rows['ai_key_openai'], $before );

    $wpdb                       = $db( [ 'ai_provider' => 'openai', 'ai_key_openai' => $key, 'ai_model_openai' => 'gpt-4o' ] );
    $GLOBALS['ystp_no_openssl'] = true;
    [ $ok, $data ]              = $save( [ 'ai_model_openai' => 'gpt-4.1', 'ai_key_openai' => 'new-key' ] );
    t( '主機缺 OpenSSL：不存明文，告訴店家原因', false === $ok && str_contains( $data['message'], 'OpenSSL' ) && ! str_contains( $data['message'], 'new-key' ), $data['message'] );
    same( '主機缺 OpenSSL：這次的設定都沒有動', $wpdb->rows, [ 'ai_provider' => 'openai', 'ai_key_openai' => $key, 'ai_model_openai' => 'gpt-4o' ] );
    same( '主機缺 OpenSSL：還沒加密的舊金鑰照用', $used(), $key );
    same( '主機缺 OpenSSL：只改模型照常存', [ $save( [ 'ai_key_openai' => '', 'ai_model_openai' => 'gpt-4.1' ] )[0], $wpdb->rows['ai_model_openai'] ], [ true, 'gpt-4.1' ] );
    $wpdb = $db( [ 'ai_provider' => 'openai' ] );
    $wpdb->fail = true;
    same( '資料庫沒有寫進去：不說已儲存', $save( [ 'ai_key_openai' => $key ] )[0], false );

    echo "\n== 3. 升級時把舊的明文加密一次 ==\n";
    $upgrade = static function ( string $from ): void {
        ystp_request( 'zh_TW', '/' );
        $GLOBALS['ystp_options']['ys_tp_schema_version'] = $from;
        ( new ReflectionProperty( Repo::class, 'cache' ) )->setValue( null, [
            ( new ReflectionClass( YSTPAddonsModules::class ) )->getConstant( 'STATUS_KEY' ) => array_fill_keys( array_keys( YSTPAddonsModules::all() ), false ),
            'builtin_mode' => 'keep', 'hide_tp_upsell' => 0, 'switcher_floating_enabled' => 0, 'compat_auto_disable' => 0,
        ] );
        ( new ReflectionProperty( YSTPAddonsModules::class, 'status_cache' ) )->setValue( null, null );
        ( new ReflectionProperty( YSTPAddonsPlugin::class, 'instance' ) )->setValue( null, null );
        YSTPAddonsPlugin::instance();
    };
    // 資料表升級用的 WordPress 檔案：測試的 ABSPATH 底下沒有，放一份空的
    @mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
    file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\nif ( ! function_exists( 'dbDelta' ) ) { function dbDelta( \$sql ) { return []; } }\n" );
    register_shutdown_function( static function (): void {
        @unlink( ABSPATH . 'wp-admin/includes/upgrade.php' );
        @rmdir( ABSPATH . 'wp-admin/includes' );
        @rmdir( ABSPATH . 'wp-admin' );
        @rmdir( rtrim( ABSPATH, '/' ) );
    } );

    $sealed = Secret::seal( 'claude-key' );
    $wpdb   = $db( [ 'ai_provider' => 'gemini', 'ai_key_openai' => $key, 'ai_key_gemini' => '12345678', 'ai_key_claude' => $sealed, 'ai_model_openai' => 'gpt-4o', 'ai_keyword' => '說明' ] );
    $upgrade( '0' );
    t( '明文都換成封包', str_starts_with( $wpdb->rows['ai_key_openai'], 'ys1:' ) && str_starts_with( $wpdb->rows['ai_key_gemini'], 'ys1:' ) );
    same( '已經加密的不再加一次；其他設定不動', [ $wpdb->rows['ai_key_claude'], $wpdb->rows['ai_model_openai'], $wpdb->rows['ai_keyword'] ], [ $sealed, 'gpt-4o', '說明' ] );
    same( '供應商照常拿到原本的金鑰（全是數字的也是）', $used(), '12345678' );
    $after = $wpdb->rows;
    $upgrade( YS_TP_VERSION );
    same( '之後的請求不再處理', $wpdb->rows, $after );

    $wpdb                = $db( [ 'ai_key_openai' => $key ] );
    $wpdb->before_update = static function () use ( $wpdb ): void { $wpdb->rows['ai_key_openai'] = 'saved-meanwhile'; };
    $upgrade( '0' );
    same( '升級當下店家剛好存了新的：不蓋掉', $wpdb->rows['ai_key_openai'], 'saved-meanwhile' );

    $wpdb                       = $db( [ 'ai_provider' => 'openai', 'ai_key_openai' => $key ] );
    $GLOBALS['ystp_no_openssl'] = true;
    $upgrade( '0' );
    same( '沒辦法加密：舊值留著照用，網站照常', [ $wpdb->rows['ai_key_openai'], $used() ], [ $key, $key ] );

    echo "\n== 4. 設定頁 ==\n";
    $GLOBALS['ystp_no_openssl'] = false;
    $page = static function () use ( $db ): string {
        ystp_request( 'zh_TW', '/wp-admin/admin.php' );
        $meta    = [ 'icon' => 'x', 'desc' => '' ];
        $enabled = true;
        ob_start();
        include YS_TP_PLUGIN_DIR . 'templates/admin/ai_translate.php';
        $html = (string) ob_get_clean();
        preg_match( '~<div class="ystp-ai-provider-block" data-provider="openai".*?(?=<div class="ystp-ai-provider-block" data-provider="gemini")~s', $html, $m );
        return $m[0] ?? '';
    };
    $db( [ 'ai_provider' => 'openai', 'ai_key_openai' => Secret::seal( $key ) ] );
    $html = $page();
    t( '有金鑰：只顯示末四碼', str_contains( $html, '已設定（••••9876）' ) && str_contains( $html, '留空表示保留既有金鑰。' ) && ! str_contains( $html, $key ) && ! str_contains( $html, 'ys1:' ) && ! str_contains( $html, 'ystp-field-error' ), $html );
    $db( [ 'ai_provider' => 'openai', 'ai_key_openai' => $other( $key ) ] );
    $html = $page();
    t( '解不開：請店家重新輸入，不顯示封包', str_contains( $html, 'ystp-field-error' ) && str_contains( $html, '請重新輸入' ) && ! str_contains( $html, '已設定' ) && ! str_contains( $html, 'ys1:' ) && ! str_contains( $html, '留空表示保留既有金鑰。' ), $html );
    same( '解不開：供應商當成沒有金鑰', $used(), '' );
    $save( [ 'ai_key_openai' => 'typed-again' ] );
    same( '重新輸入之後就能用', $used(), 'typed-again' );
    t( '重新輸入之後不再提示', ! str_contains( $page(), 'ystp-field-error' ) );
    $db( [ 'ai_provider' => 'openai', 'ai_key_openai' => Secret::seal( $key ) ] );
    $GLOBALS['ystp_no_openssl'] = true;
    t( '主機缺 OpenSSL：說原因，不叫店家重新輸入（輸入了也存不進去）', str_contains( $html = $page(), 'OpenSSL' ) && ! str_contains( $html, '請重新輸入' ), $html );
    $db( [ 'ai_provider' => 'openai' ] );
    $html = $page();
    t( '還沒填過：沒有紅字', str_contains( $html, 'placeholder="sk-..."' ) && ! str_contains( $html, 'ystp-field-error' ), $html );

    ystp_finish();
}
