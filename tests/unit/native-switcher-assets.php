<?php
/**
 * 單元測試：用本外掛的切換器時，不載入 TranslatePress 內建切換器的樣式與腳本（YSTPAddonsNativeSwitcherAssets）
 *
 * 執行：php tests/unit/native-switcher-assets.php [--tp=<translatepress-multilingual 目錄>]
 *
 * @package YangSheep\TPAddons\Tests
 */

define( 'YSTP_WITHOUT_TRANSLATEPRESS', true );
require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Modules\LanguageSwitcher\YSTPAddonsNativeSwitcherAssets as Assets;

if ( ! class_exists( Assets::class ) ) {
    t( 'YSTPAddonsNativeSwitcherAssets 存在', false );
    ystp_finish();
}

$css  = "<link rel='stylesheet' id='trp-language-switcher-v2-css' href='https://example.test/wp-content/plugins/translatepress-multilingual/assets/css/trp-language-switcher-v2.css?ver=3.4.3' media='all' />\n";
$js   = '<script src="https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-frontend-language-switcher.js?ver=3.4.3" id="trp-language-switcher-js-v2-js"></script>' . "\n";
$rest = "<link rel='stylesheet' id='ys-tp-switcher-css' href='https://example.test/a.css' />\n";
$ours = '<div class="ystp-ls ystp-ls--dropdown" data-no-translation data-ls-root><button>繁體中文</button></div>';
$page = static fn( string $body ): string => "<html><head>{$css}{$js}{$rest}</head><body class=\"home translatepress-zh_TW\">{$body}</body></html>";
$bare = static fn( string $body ): string => "<html><head>{$rest}</head><body class=\"home translatepress-zh_TW\">{$body}</body></html>";
$run  = static fn( string $html, int $phase = PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL ): string => ( new Assets() )->filter_buffer( $html, $phase );

same( '頁面只有本外掛的切換器：拿掉兩支', $run( $page( $ours ) ), $bare( $ours ) );
same( '雙引號、屬性順序不同也認得', Assets::remove( '<link id="trp-language-switcher-v2-css" rel="stylesheet" href="x">' . $ours ), $ours );
same( 'gettext 標記外層（trp-wrap）不算 TranslatePress 的切換器', $run( $page( $ours . '<trp-wrap class="trp-wrap">x</trp-wrap>' ) ), $bare( $ours . '<trp-wrap class="trp-wrap">x</trp-wrap>' ) );
same( '頁面沒有本外掛的切換器：不動', $run( $page( '<p>x</p>' ) ), $page( '<p>x</p>' ) );
same( '只有文字提到 ystp-ls：不動', $run( $page( '<p>ystp-ls</p>' ) ), $page( '<p>ystp-ls</p>' ) );
foreach ( [
    '短代碼'         => '<div class="trp-language-switcher trp-ls-dropdown trp-shortcode-switcher">EN</div>',
    '浮動'           => '<nav class="trp-language-switcher trp-floating-switcher">EN</nav>',
    '選單'           => '<li class="menu-item trp-language-switcher-container trp-menu-ls-item"><a href="/en/">EN</a></li>',
    '選單（單引號）' => "<li class='menu-item trp-menu-ls-item'><a href='/en/'>EN</a></li>",
] as $name => $native ) {
    same( "頁面另外放了 TranslatePress 的切換器（{$name}）：不動", $run( $page( $ours . $native ) ), $page( $ours . $native ) );
}
same( '分段送出（不是完整頁面）：不動', $run( $page( $ours ), PHP_OUTPUT_HANDLER_START ), $page( $ours ) );
same( '沒有載入內建切換器時逐字不變', $run( $bare( $ours ) ), $bare( $ours ) );

echo "\n== 掛接 ==\n";
$start = static function (): bool {
    $level = ob_get_level();
    ( new Assets() )->start();
    $on = ob_get_level() > $level;
    if ( $on ) {
        ob_end_clean();
    }
    return $on;
};
ystp_reset_wp();
( new Assets() )->boot();
same( '掛在 template_redirect 最晚的順位', array_keys( $GLOBALS['ystp_filters']['template_redirect'] ?? [] ), [ PHP_INT_MAX ] );
same( '一般頁面：開始緩衝', $start(), true );
$_REQUEST['trp-edit-translation'] = 'preview';
same( '翻譯編輯器：不處理', $start(), false );
ystp_reset_wp();
add_filter( 'ys_tp_disable_native_switcher_assets', '__return_false' );
same( '濾器回傳 false：不處理', $start(), false );
ystp_reset_wp();
ob_start();
( new Assets() )->start();
echo $page( $ours ); // phpcs:ignore
ob_end_flush();
same( '實際經過輸出緩衝', (string) ob_get_clean(), $bare( $ours ) );

$tp = $GLOBALS['ystp_args']['tp'] . '/includes/class-language-switcher-v2.php';
if ( is_file( $tp ) ) {
    $source = (string) file_get_contents( $tp );
    t( 'TranslatePress 載入時用的代號與本外掛認的相同', str_contains( $source, "'trp-language-switcher-v2'," ) && str_contains( $source, "'trp-language-switcher-js-v2'," ) );
}

ystp_finish();
