<?php
/**
 * 內建譯文接到 TranslatePress
 *
 * 只在顯示時翻譯，兩個地方：
 * 1. TranslatePress 查一般字串時（trp_get_existing_translations）：店家沒有譯文的 YS CART 字句補上內建譯文。
 *    補的字不寫進字串表、不送自動翻譯；翻譯編輯器預覽時才以「未翻譯」收進字串表，店家才能點選修改
 * 2. TranslatePress 開始處理頁面時（trp_before_translate_content）：gettext 標記裡還是中文的字、前台腳本的字典、
 *    給腳本用的屬性、範本裡的內嵌腳本。這些 TranslatePress 不查一般字串表，在這裡換成譯文
 *
 * 選項列（購物車等處的「大杯：原味 ×2」）是一般文字，分不出來源的比對條件不會換它，所以依元素的屬性認出來、在第 2 步整列比；
 * REST 回應的同一種列（option_lines）用 option_lines() 比，兩邊的字相同。
 *
 * 另外登記 YS CART 元素裡 TranslatePress 預設不翻的屬性（商品圖的替代文字、表格在手機上顯示的欄名等），
 * 沒有內建譯文的字由 TranslatePress 照一般字串處理，店家可以自己填譯文。
 *
 * 店家在 TranslatePress 填過的譯文（一般字串、gettext 字串）優先；句子裡的商品名等代入值也用店家的譯文。
 * 設定頁選「用內建譯文覆蓋」時，內建有收錄的句子改用內建的；一樣只在顯示時換，站上的譯文留著，改回來就恢復。
 * 生效條件見 YSTPAddonsBuiltinPacks；後台頁面、寄信期間、不經過 rest_pre_echo_response 的 REST 內容都不處理。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

use YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsBuiltinTranslation {

    /** 設定鍵：站上已經有譯文的句子，keep 保留（預設）、override 用內建覆蓋 */
    public const SETTING = 'builtin_mode';

    /** 內建譯文涵蓋的 gettext 網域開頭 */
    public const DOMAIN_PREFIX = 'ys-';

    /** TranslatePress「人工核可」的狀態值（取不到元件常數時用） */
    private const STATUS_HUMAN = 2;

    /** 整份都是字句的腳本字典：變數名稱是 ys…Text（自選口味外掛），或綠界外掛結帳頁改付款方式時的提示 */
    private const TEXT_VARIABLE = '/\b(?:ys[A-Z]\w*Text|ysCartEcpayCheckoutStore)\s*=\s*$/';

    /** 自選口味外掛改數量時，用這份字典把「每組」從兩邊的選項列拿掉再比是不是同一列，見 script() */
    private const COMPARE_VARIABLE = '/\bysFlavorKitSetText\s*=\s*$/';

    /** 腳本字典裡整個子樹都是字句的鍵；分期選項的字串只有選單上那一行字，其他是數字 */
    private const TEXT_GROUPS = [ 'texts', 'labels', 'componentLabels', 'installment_options', 'shopline_installment_options' ];

    /** JSON 屬性裡單獨的字句欄位：鍵名完全相符 */
    private const JSON_KEYS = [ 'price_label', 'button_label', 'gift_card_title', 'status_label', 'message', 'hint', 'note' ];

    /** JSON 屬性裡單獨的字句欄位：鍵名結尾 */
    private const JSON_SUFFIXES = [ '_message', '_notice', '_hint', '_text' ];

    /** 內嵌腳本拼接句子用的標點；整段腳本只有這些時不動（可能是拿來拆字的） */
    private const PUNCTUATION = [ '：' => ': ', '（' => ' (', '）' => ')', '，' => ', ', '；' => '; ', '、' => ', ', '。' => '.', '　' => ' ' ];

    /**
     * YS CART 元素裡要翻的屬性：屬性 => 選擇器
     */
    private const ATTRIBUTES = [
        'data-label'                                => 'table[class*="ys-ec-"] td[data-label], [class*="ys-ec-"][data-label]',
        'data-product-title'                        => '[class*="ys-ec-"][data-product-title]',
        'data-copied-label'                         => '[class*="ys-ec-"][data-copied-label]',
        'data-show-label'                           => '[class*="ys-ec-"][data-show-label]',
        'data-hide-label'                           => '[class*="ys-ec-"][data-hide-label]',
        'data-base-label'                           => '[class*="ys-ec-"][data-base-label]',
        'data-confirm'                              => '[class*="ys-ec-"][data-confirm]',
        'data-ys-confirm'                           => '[data-ys-confirm]',
        'data-ys-ec-label'                          => '[data-ys-ec-label]',
        'data-ys-ec-claimed-label'                  => '[data-ys-ec-claimed-label]',
        'data-ys-ec-dialog-fallback'                => '[data-ys-ec-dialog-fallback]',
        'data-ys-ec-birthday-required-message'      => '[data-ys-ec-birthday-required-message]',
        'data-ys-ec-cod-shipping-incompatible'      => '[data-ys-ec-cod-shipping-incompatible]',
        'data-ys-ec-sub-card-repay-notice'          => '[data-ys-ec-sub-card-repay-notice]',
        'data-ys-ec-renewal-card-label'             => '[data-ys-ec-renewal-card-label]',
        'data-ys-ec-renewal-collect-current-label'  => '[data-ys-ec-renewal-collect-current-label]',
        'data-ys-ec-repay-idle-label'               => '[data-ys-ec-repay-idle-label]',
        'data-ys-repay-method-label'                => '[data-ys-repay-method-label]',
        'data-ys-flavor-kit-unit'                   => '[data-ys-flavor-kit-unit]',
    ];

    /** 選項列：購物車、迷你購物車、結帳、感謝頁、會員中心訂單；裡面只有文字與 gettext 標記 */
    private const OPTION_LINE = '~(<([a-z]+)\s[^>]*?\bdata-ys-ec-(?:cart-option-line|mini-cart-option-line|checkout-option-line|ty-option|order-option)(?=[\s=>])[^>]*+)>((?:[^<]++|</?trp-gettext\b[^>]*+>)*+)(?=</\2>)~i';

    /** 購物車列裡給腳本換字用的選項列（JSON：買一組的寫法、買好幾組的寫法）：要和頁面上的選項列同樣的字 */
    private const OPTION_LINES_ATTRIBUTE = 'data-ys-flavor-kit-lines';

    /** TranslatePress 還沒換成標籤的 gettext 標記 */
    private const RAW_TAG = '~#!trpst#\\\\*/?trp-gettext.*?#!trpen#~is';

    /** TranslatePress 包住 gettext 字串的標記（開頭、結尾；含跳脫過的寫法，JSON 裡的結尾帶反斜線） */
    private const TAG = '~((?:<|&lt;)(?:\\\\*/)?trp-gettext(?:[^<>&]*)(?:>|&gt;))~i';

    /** 一個開頭標籤（屬性值裡可以有 gettext 標記），或表格的結尾 */
    private const ELEMENT = '~</table\s*+>|<[a-z][a-z0-9:-]*+(?:\s++(?:[^\s"\'<>=/]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>]++))?+|/))*+\s*+/?+>~i';

    /** @var array<string, true>|null 這個請求處理過的頁面裡出現的 ATTRIBUTES 屬性與 alt（null＝還沒處理過頁面） */
    private ?array $present = null;

    /**
     * 掛上濾器
     */
    public function boot(): void {
        // 30：排在 YS CART REST 回應的 Gettext 譯文（20）之後，店家的譯文先填
        add_filter( 'trp_get_existing_translations', [ $this, 'fill_missing' ], 30, 5 );
        // 500：排在 TranslatePress 與本外掛其他模組的前置處理之後
        add_filter( 'trp_before_translate_content', [ $this, 'translate_output' ], 500 );
        add_filter( 'trp_node_accessors', [ $this, 'register_attributes' ], 20 );
        // 11：TranslatePress 在 init 10 載入這個語言的 gettext 譯文
        add_action( 'init', [ $this, 'override_gettext' ], 11 );
        // 1000：排在各外掛加上自己的列之後
        add_filter( 'ys_ec_cart_line_option_rows', [ $this, 'plain_option_rows' ], 1000 );
    }

    /**
     * 設定是不是「用內建譯文覆蓋」；翻譯編輯器預覽時一律當成保留，店家才看得到自己填的譯文
     */
    public static function overrides(): bool {
        return ! self::is_editor_preview() && 'override' === YSTPAddonsSettingsRepo::get( self::SETTING, 'keep' );
    }

    /**
     * init：選「用內建譯文覆蓋」時，TranslatePress 載入的 gettext 譯文換成內建的（只換這個請求裡的，不寫資料庫）
     *
     * 只換已經有譯文的：沒有譯文的不能在這裡補，否則 __() 會開始拿到英文，寫進訂單與備註的字就變成英文。
     */
    public function override_gettext(): void {
        global $trp_translated_gettext_texts;
        if ( ! is_array( $trp_translated_gettext_texts ) || ( is_admin() && ! wp_doing_ajax() ) ) {
            return;
        }
        $pack = YSTPAddonsBuiltinPacks::current();
        if ( null === $pack || ! self::overrides() ) {
            return;
        }
        foreach ( $trp_translated_gettext_texts as $key => $row ) {
            $domain = is_array( $row ) ? (string) ( $row['domain'] ?? $row['tt_domain'] ?? '' ) : '';
            if ( 0 !== strncmp( $domain, self::DOMAIN_PREFIX, strlen( self::DOMAIN_PREFIX ) ) || empty( $row['translated'] ) ) {
                continue;
            }
            $builtin = $pack->literal( (string) ( $row['original'] ?? $row['tt_original'] ?? '' ) );
            if ( null !== $builtin ) {
                $trp_translated_gettext_texts[ $key ]['translated'] = $builtin;
            }
        }
    }

    /**
     * trp_get_existing_translations：店家沒有譯文的 YS CART 字句補上內建譯文
     *
     * @param mixed $dictionary 原文 => 資料列；查詢失敗時是 false
     * @param mixed $query      SQL（不使用）
     * @param mixed $strings    TranslatePress 要查的字串
     * @param mixed $language   語言碼
     * @return mixed
     */
    public function fill_missing( $dictionary, $query = '', $strings = [], $language = '', $block_type = null ) {
        if ( YSTPAddonsStoreTranslations::is_running() || ! is_array( $dictionary ) || ! is_array( $strings ) || [] === $strings || ! is_string( $language ) ) {
            return $dictionary;
        }
        $pack = $this->pack( $language );
        if ( null === $pack ) {
            return $dictionary;
        }

        try {
            $override = self::overrides();
            $missing  = [];
            foreach ( $strings as $string ) {
                if ( is_string( $string ) && YSTPAddonsBuiltinPack::has_chinese( $string ) && ( $override || '' === YSTPAddonsStoreTranslations::translated( $dictionary[ $string ] ?? null, $string ) ) ) {
                    $missing[ $string ] = true;
                }
            }
            if ( [] === $missing ) {
                return $dictionary;
            }

            $mode = YSTPAddonsRestTranslation::is_translating() ? YSTPAddonsBuiltinPack::RESPONSE : YSTPAddonsBuiltinPack::PAGE;
            $want = [];
            foreach ( $missing as $string => $unused ) {
                $pack->translate( (string) $string, $mode, static function ( string $name ) use ( &$want ): ?string {
                    $want[ $name ] = true;
                    return null;
                } );
            }
            $names  = self::names( YSTPAddonsStoreTranslations::find( array_keys( $want ), $language, $dictionary ), true );
            $filled = [];
            foreach ( $missing as $string => $unused ) {
                $string = (string) $string;
                $found  = $pack->translate( $string, $mode, $names );
                if ( null === $found ) {
                    continue;
                }
                $dictionary[ $string ] = (object) [
                    'original'   => $string,
                    'translated' => self::keep_outer_spaces( $found ),
                    'status'     => $this->status_human(),
                    'block_type' => 0,
                ];
                $filled[] = $string;
            }
            if ( [] !== $filled && self::is_editor_preview() ) {
                $this->collect_for_editor( $filled, $language );
            }
        } catch ( \Throwable $e ) {
            return $dictionary;
        }
        return $dictionary;
    }

    /**
     * trp_before_translate_content：gettext 標記、腳本字典、JSON 屬性、內嵌腳本裡的中文換成譯文
     *
     * 走兩遍：先收集要查的字，一次查完店家的一般字串譯文，再換字。
     *
     * @param mixed $output 頁面內容
     * @return mixed
     */
    public function translate_output( $output ) {
        if ( ! is_string( $output ) || '' === $output ) {
            return $output;
        }
        $this->present ??= [];
        if ( false === stripos( $output, 'trp-gettext' ) && false === strpos( $output, 'ys-ec' ) && false === strpos( $output, 'ysEc' ) ) {
            return $output;
        }
        // 整份是 JSON：TranslatePress 會拆開逐值再送進來
        if ( in_array( ltrim( $output )[0] ?? '', [ '{', '[' ], true ) && null !== json_decode( $output ) ) {
            return $output;
        }
        $language = YSTPAddonsTP::current_language();
        $pack     = $this->pack( $language );
        if ( null === $pack ) {
            return $output;
        }

        foreach ( [ 'alt' => '' ] + self::ATTRIBUTES as $attribute => $unused ) {
            if ( false !== strpos( $output, 'ys-ec' ) && false !== strpos( $output, $attribute . '=' ) ) {
                $this->present[ $attribute ] = true;
            }
        }

        try {
            $done = self::twice( $pack, $language, fn( callable $text ): string => $this->walk( $output, $text, $pack ) );
        } catch ( \Throwable $e ) {
            return $output;
        }
        return null === $done || '' === $done ? $output : $done;
    }

    /**
     * REST 回應的選項列（一般文字）=> 與頁面上同一列相同的譯文；沒有整列譯文的照原文
     *
     * 只查，不交給 TranslatePress：裡面可能有顧客自己填的內容，不收進字串表、不送自動翻譯。
     *
     * @param list<string> $lines
     * @return array<string, string>
     */
    public static function option_lines( array $lines, string $language ): array {
        try {
            $pack = self::pack( $language );
            return null === $pack ? [] : self::twice( $pack, $language, static function ( callable $text ) use ( $lines ): array {
                $out = [];
                foreach ( $lines as $line ) {
                    $out[ $line ] = self::option_text( $line, $text );
                }
                return $out;
            } ) ?? [];
        } catch ( \Throwable $e ) {
            return [];
        }
    }

    /**
     * ys_ec_cart_line_option_rows：拿掉外掛用 __() 帶進來的 TranslatePress 標記
     *
     * YS CART 把標籤截到 40 字、內容截到 200 字，標記自己就有八十幾個字，被截斷後剩下的會顯示出來；
     * 同一份列也會寫進訂單。
     *
     * @param mixed $rows
     * @return mixed
     */
    public function plain_option_rows( $rows ) {
        if ( ! is_array( $rows ) ) {
            return $rows;
        }
        array_walk_recursive( $rows, static function ( &$value ): void {
            if ( is_string( $value ) && false !== stripos( $value, '#!trpst#' ) ) {
                $value = preg_replace( self::RAW_TAG, '', $value ) ?? $value;
            }
        } );
        return $rows;
    }

    /**
     * 走兩遍 $run( 查字的函式 )：先收集要查的字，一次查完店家的一般字串譯文，再換字；沒有要查的字時回 null
     *
     * 查字的函式：function( string $text, bool $html, string $mode = CODE ): ?string
     *
     * @return mixed
     */
    private static function twice( YSTPAddonsBuiltinPack $pack, string $language, callable $run ) {
        $want = [];
        $note = static function ( string $text ) use ( &$want ): ?string {
            $want[ trim( $text ) ] = true;
            return null;
        };
        $run( static function ( string $text, bool $html, string $mode = YSTPAddonsBuiltinPack::CODE ) use ( $pack, $note ): ?string {
            $note( $text );
            return $pack->translate( $text, $mode, $note );
        } );
        if ( [] === $want ) {
            return null;
        }

        $store    = YSTPAddonsStoreTranslations::find( array_keys( $want ), $language );
        $override = self::overrides();
        return $run( static function ( string $text, bool $html, string $mode = YSTPAddonsBuiltinPack::CODE ) use ( $pack, $store, $override ): ?string {
            $names = self::names( $store, $html );
            $own   = $names( trim( $text ) );
            return $override
                ? $pack->translate( $text, $mode, $names ) ?? $own
                : $own ?? $pack->translate( $text, $mode, $names );
        } );
    }

    /**
     * trp_node_accessors：登記 YS CART 元素裡要翻的屬性
     *
     * @param mixed $accessors
     * @return mixed
     */
    public function register_attributes( $accessors ) {
        if ( ! is_array( $accessors ) || null === $this->pack( YSTPAddonsTP::current_language() ) ) {
            return $accessors;
        }
        // 頁面裡沒有的屬性不登記：TranslatePress 每登記一種就要把整頁找一遍
        $attributes = null === $this->present ? self::ATTRIBUTES : array_intersect_key( self::ATTRIBUTES, $this->present );
        // 圖片替代文字：翻譯編輯器裡圖片只能有一個欄位，登記了會蓋掉換圖的欄位，所以編輯器預覽時不登記；
        // 本外掛的 SEO 模組已登記所有圖片時也不重複
        if ( ( null === $this->present || isset( $this->present['alt'] ) ) && ! self::is_editor_preview() && ! in_array( 'alt', array_column( $accessors, 'accessor' ), true ) ) {
            $attributes['alt'] = '[class*="ys-ec-"] img[alt], img[class*="ys-ec-"][alt]';
        }
        foreach ( $attributes as $attribute => $selector ) {
            $accessors[ 'ys_ec_' . str_replace( '-', '_', $attribute ) ] = [
                'selector'  => $selector,
                'accessor'  => $attribute,
                'attribute' => true,
            ];
        }
        return $accessors;
    }

    /**
     * 這個時候、這個語言要用的內建譯文；不該作用時回 null
     */
    private static function pack( string $language ): ?YSTPAddonsBuiltinPack {
        if ( $language !== YSTPAddonsTP::current_language() || doing_filter( 'wp_mail' ) ) {
            return null;
        }
        if ( is_admin() && ! wp_doing_ajax() ) {
            return null;
        }
        // TranslatePress 自己的 ajax（翻譯編輯器）要看到字串表真正的內容
        if ( wp_doing_ajax() && 0 === strpos( sanitize_text_field( $_REQUEST['action'] ?? '' ), 'trp_' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷動作名稱，不寫入任何資料。
            return null;
        }
        // REST 請求裡還沒要輸出的內容（可能要寫進資料庫）維持原文
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! doing_filter( 'rest_pre_echo_response' ) ) {
            return null;
        }
        return YSTPAddonsBuiltinPacks::current();
    }

    /* ───────────── 店家的譯文 ───────────── */

    /**
     * 查店家譯文的函式：拿掉標籤；$html＝true 時回頁面上的寫法，否則回純文字
     *
     * @param array<string, string> $store
     */
    private static function names( array $store, bool $html ): callable {
        return static function ( string $text ) use ( $store, $html ): ?string {
            $found = $store[ $text ] ?? $store[ esc_html( $text ) ] ?? null;
            if ( null === $found ) {
                return null;
            }
            $found = trim( wp_strip_all_tags( $found ) );
            if ( ! $html ) {
                // &lt;、&gt; 不解回：腳本可能把字典的字當 HTML 放進頁面
                $found = html_entity_decode( str_replace( [ '&lt;', '&gt;' ], [ '&amp;lt;', '&amp;gt;' ], $found ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            }
            return '' === $found ? null : $found;
        };
    }

    private function status_human(): int {
        $query = YSTPAddonsTP::component( 'query' );
        return is_object( $query ) && method_exists( $query, 'get_constant_human_reviewed' ) ? (int) $query->get_constant_human_reviewed() : self::STATUS_HUMAN;
    }

    /**
     * 譯文自己帶的前後空白（接在連結或數字旁邊的片段）：TranslatePress 寫回時會去掉空白，改用實體保留
     */
    private static function keep_outer_spaces( string $text ): string {
        return (string) preg_replace( '/^ | $/', '&#32;', $text );
    }

    private static function is_editor_preview(): bool {
        return 'preview' === ( $_REQUEST['trp-edit-translation'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是不是翻譯編輯器預覽，不寫入請求內容。
    }

    /**
     * 翻譯編輯器預覽：顯示了內建譯文的字以「未翻譯」收進字串表（TranslatePress 靠字串表的編號讓店家點選修改）
     *
     * @param list<string> $strings
     */
    private function collect_for_editor( array $strings, string $language ): void {
        $query = YSTPAddonsTP::component( 'query' );
        if ( ! is_object( $query ) || ! method_exists( $query, 'insert_strings' ) || ! method_exists( $query, 'get_string_ids' ) ) {
            return;
        }
        $existing = $query->get_string_ids( $strings, $language );
        $new      = array_values( array_filter( $strings, static fn( $string ) => ! isset( $existing[ $string ] ) ) );
        if ( [] !== $new && apply_filters( 'trp_allow_string_saving', true, $new, [] ) ) {
            $query->insert_strings( $new, $language, null );
        }
    }

    /* ───────────── 頁面內容 ───────────── */

    /**
     * 走過整份內容，每段 YS CART 的字交給 $text( 原文, 是否為 HTML 寫法 )，有譯文就換掉
     */
    private function walk( string $output, callable $text, YSTPAddonsBuiltinPack $pack ): string {
        $parts = preg_split( '~(<script\b[^>]*>)(.*?)(?=</script)~is', $output, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return $output;
        }
        // 依序是：腳本外的內容、<script …>、腳本內容，每三段一組
        foreach ( $parts as $i => $part ) {
            if ( '' === $part || 1 === $i % 3 ) {
                continue;
            }
            $parts[ $i ] = 0 === $i % 3 ? $this->markup( $part, $text ) : $this->script( $parts[ $i - 1 ], $part, $text, $pack );
        }
        return implode( '', $parts );
    }

    /**
     * 腳本以外的內容：先換 YS CART 元素的屬性，再換 gettext 標記
     */
    private function markup( string $html, callable $text ): string {
        if ( false !== strpos( $html, 'ys-ec-' ) || false !== strpos( $html, 'data-ys-' ) ) {
            $table = false;
            $html  = preg_replace_callback( self::ELEMENT, function ( array $m ) use ( $text, &$table ): string {
                if ( '/' === $m[0][1] ) {
                    $table = false;
                    return $m[0];
                }
                $own   = 1 === preg_match( '~\sclass=["\'][^"\']*ys-ec-~i', $m[0] );
                $table = $table || ( $own && 0 === strncasecmp( $m[0], '<table', 6 ) );
                if ( false === strpos( $m[0], 'data-' ) ) {
                    return $m[0];
                }
                return preg_replace_callback( '~(?<=\s)(data-[a-z0-9-]++)="([^"]*+)"~', function ( array $a ) use ( $text, $own, $table ): string {
                    $ours = 0 === strncmp( $a[1], 'data-ys-', 8 );
                    return $ours || $own || ( $table && 'data-label' === $a[1] ) ? $this->attribute( $a[1], $a[2], $text, $ours ) ?? $a[0] : $a[0];
                }, $m[0] ) ?? $m[0];
            }, $html ) ?? $html;
        }
        if ( ! self::is_editor_preview() && 1 === preg_match( '~data-ys-ec-[a-z-]*option~', $html ) ) {
            $html = preg_replace_callback( self::OPTION_LINE, static function ( array $m ) use ( $text ): string {
                $plain = (string) preg_replace( self::TAG, '', $m[3] );
                $found = self::option_line( $plain, $text );
                return $m[1] . ( null === $found ? '>' . $plain : ' data-no-translation="">' . $found );
            }, $html ) ?? $html;
        }
        return false === stripos( $html, 'trp-gettext' ) ? $html : $this->marked( $html, $text );
    }

    /**
     * 一整列選項在頁面上的寫法；中文的部分有一個沒有譯文就回 null（整列照原文，不半中半英）
     */
    private static function option_line( string $html, callable $text ): ?string {
        $found = YSTPAddonsBuiltinPack::has_chinese( $html ) ? $text( $html, true, YSTPAddonsBuiltinPack::RESPONSE ) : null;
        return null === $found ? null : esc_html( $found );
    }

    /**
     * 同一列當一般文字用時的寫法（腳本拿來和頁面上的字比、或放進頁面），與頁面上顯示的相同
     */
    private static function option_text( string $line, callable $text ): string {
        $plain = (string) preg_replace( self::TAG, '', $line );
        $found = self::option_line( esc_html( $plain ), $text );
        return null === $found ? $plain : html_entity_decode( $found, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * YS CART 元素的一個屬性：整個值是一句話的（ATTRIBUTES），或值是 JSON 的；不用換時回 null
     *
     * 元素的內容整段是 gettext 字串時，TranslatePress 連它的屬性也不翻，所以有譯文的在這裡換，
     * 並比照 TranslatePress 加上「這個屬性已處理」的標記（data-no-translation-屬性）。
     */
    private function attribute( string $name, string $value, callable $text, bool $json ): ?string {
        if ( self::OPTION_LINES_ATTRIBUTE === $name ) {
            $lines = json_decode( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true );
            if ( ! is_array( $lines ) || self::is_editor_preview() ) {
                return null;
            }
            array_walk_recursive( $lines, static function ( &$line ) use ( $text ): void {
                $line = is_string( $line ) ? self::option_text( $line, $text ) : $line;
            } );
            return $name . '="' . esc_attr( (string) json_encode( $lines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) ) . '"';
        }
        if ( $json && 1 === preg_match( '/^\s*[\[{]/', $value ) ) {
            $plain = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $done  = $this->json( $plain, 0, $text, true, false );
            return null === $done || strlen( $plain ) !== $done[1] || $done[0] === $plain ? null : $name . '="' . esc_attr( $done[0] ) . '"';
        }
        if ( ! isset( self::ATTRIBUTES[ $name ] ) || false !== stripos( $value, 'trp-gettext' ) || ! YSTPAddonsBuiltinPack::has_chinese( $value ) ) {
            return null;
        }
        $found = $text( $value, true );
        return null === $found ? null : $name . '="' . esc_html( $found ) . '" data-no-translation-' . $name . '=""';
    }

    /**
     * gettext 標記裡的字；標記裡還有標記時先比整句，沒有收錄再換裡面的
     */
    private function marked( string $html, callable $text ): string {
        $tokens = preg_split( self::TAG, $html, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $tokens ) ) {
            return $html;
        }
        // 每一層：開頭標記、原樣內容、拿掉標記的內容、換過字的內容、裡面有沒有標記
        $stack = [ [ '', '', '', '', false ] ];
        foreach ( $tokens as $i => $token ) {
            $top = count( $stack ) - 1;
            if ( 0 === $i % 2 ) {
                $stack[ $top ][1] .= $token;
                $stack[ $top ][2] .= $token;
                $stack[ $top ][3] .= $token;
                continue;
            }
            if ( 1 !== preg_match( '~^(?:<|&lt;)\\\\*/~', $token ) ) {
                $stack[] = [ $token, '', '', '', false ];
                continue;
            }
            if ( 0 === $top ) {
                $stack[0][1] .= $token;
                $stack[0][3] .= $token;
                continue;
            }
            [ $open, $raw, $plain, $done, $nested ] = array_pop( $stack );
            // 結尾帶反斜線的是 JSON 裡的字，不在這裡處理
            $new = false === strpos( $token, '\\' ) ? $this->inner( $plain, $done, $nested, $text ) : $raw;
            $top--;
            // 裡面這句在標籤的屬性裡：不影響外層句子的比對，外層整句換掉時也要是換過的
            $at     = $top > 0 ? strrpos( $stack[ $top ][2], '<' ) : false;
            $inside = false !== $at && false === strpos( $stack[ $top ][2], '>', $at );
            $stack[ $top ][1] .= $open . $raw . $token;
            $stack[ $top ][2] .= $inside ? (string) preg_replace( self::TAG, '', $new ) : $plain;
            $stack[ $top ][3] .= $open . $new . $token;
            $stack[ $top ][4]  = true;
        }
        // 少了結尾的標記：內容照接回去
        while ( count( $stack ) > 1 ) {
            $frame = array_pop( $stack );
            $stack[ count( $stack ) - 1 ][3] .= $frame[0] . $frame[3];
        }
        return $stack[0][3];
    }

    /**
     * 一個 gettext 標記的內容
     *
     * @param string $plain  拿掉裡面標記的內容
     * @param string $done   裡面的標記已換過字的內容
     * @param bool   $nested 裡面還有標記
     */
    private function inner( string $plain, string $done, bool $nested, callable $text ): string {
        if ( ! YSTPAddonsBuiltinPack::has_chinese( $plain ) ) {
            return $done;
        }
        $found = $text( $plain, true );
        if ( null !== $found ) {
            return false === strpos( $plain, '<' ) ? esc_html( $found ) : $found;
        }
        return $nested || false === strpos( $plain, '<' ) ? $done : $this->text_nodes( $plain, $text );
    }

    /**
     * 帶標籤的內容逐段換字
     */
    private function text_nodes( string $html, callable $text ): string {
        $parts = preg_split( YSTPAddonsBuiltinPack::TAGS, $html, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return $html;
        }
        foreach ( $parts as $i => $part ) {
            if ( 0 === $i % 2 && YSTPAddonsBuiltinPack::has_chinese( $part ) ) {
                $found       = $text( $part, true );
                $parts[ $i ] = null === $found ? $part : esc_html( $found );
            }
        }
        return implode( '', $parts );
    }

    /* ───────────── 腳本 ───────────── */

    /**
     * YS CART 的腳本：JSON 資料只換字典，其他程式碼只換整個字面字與收錄原文完全相同的
     */
    private function script( string $tag, string $code, callable $text, YSTPAddonsBuiltinPack $pack ): string {
        if ( 1 === preg_match( '~\stype=(["\'])(?!text/javascript|application/javascript|module)[^"\']+\1~i', $tag )
            || ( 1 !== preg_match( '~\sid=(["\'])ys-ec~i', $tag ) && false === strpos( $code, 'ys-ec-' ) && false === strpos( $code, 'ysEc' ) && 1 !== preg_match( '/\b(?:ys[A-Z]\w*Text|ysCartEcpayCheckoutStore)\s*=\s*\{/', $code ) ) ) {
            return $code;
        }
        // 比對用的字典：有的列有譯文、有的維持原文，兩種寫法都要拿得掉。口味外掛以 %s 切開後逐段拿掉，所以兩種接在一起
        $both   = static function ( string $string, bool $html ) use ( $text ): ?string {
            $found = $text( $string, $html );
            return null === $found ? null : $string . '%s' . $found;
        };
        $pieces = [];
        $keys   = [];
        $cursor = 0;
        $from   = 0;
        while ( 1 === preg_match( '/\{\s*"/', $code, $m, PREG_OFFSET_CAPTURE, $from ) ) {
            $start = $m[0][1];
            $lead  = substr( $code, $cursor, $start - $cursor );
            $one   = 1 === preg_match( self::COMPARE_VARIABLE, $lead ) ? $both : $text;
            $done  = $start > 0 && in_array( $code[ $start - 1 ], [ '"', "'", '`', '\\' ], true ) ? null : $this->json( $code, $start, $one, false, 1 === preg_match( self::TEXT_VARIABLE, $lead ) );
            if ( null === $done ) {
                $from = $start + 1;
                continue;
            }
            $pieces[] = [ $lead, $done[0] ];
            $keys    += $done[2];
            $cursor   = $done[1];
            $from     = $cursor;
        }
        $pieces[] = [ substr( $code, $cursor ), '' ];
        $out      = '';
        foreach ( $pieces as [ $lead, $json ] ) {
            $out .= $this->literals( $lead, $text, $pack, $keys ) . $json;
        }
        return $out;
    }

    /**
     * 程式碼裡的字面字（略過註解）
     *
     * @param array<string|int, true> $keys 同一支腳本裡 JSON 的鍵：LABELS['訂單編號'] 是拿來查資料的，不換
     */
    private function literals( string $code, callable $text, YSTPAddonsBuiltinPack $pack, array $keys ): string {
        if ( ! YSTPAddonsBuiltinPack::has_chinese( $code ) ) {
            return $code;
        }
        $hits  = 0;
        $token = '~/\*.*?\*/|//[^\n]*+|\'(?:[^\'\\\\\n]++|\\\\.)*+\'|"(?:[^"\\\\\n]++|\\\\.)*+"~s';
        $run   = static function ( callable $one ) use ( $token, $code, $keys ): string {
            return preg_replace_callback( $token, static function ( array $m ) use ( $one, $keys ): string {
                $quote = $m[0][0];
                if ( '/' === $quote || ! YSTPAddonsBuiltinPack::has_chinese( $m[0] ) ) {
                    return $m[0];
                }
                // 用 __() 寫的字帶著 TranslatePress 的標記
                $plain = (string) preg_replace( self::TAG, '', strtr( substr( $m[0], 1, -1 ), [ '\\\\' => '\\', '\\' . $quote => $quote, '\\n' => "\n", '\\/' => '/' ] ) );
                $found = isset( $keys[ $plain ] ) ? null : $one( $plain );
                return null === $found ? $m[0] : $quote . strtr( $found, [ '\\' => '\\\\', $quote => '\\' . $quote, "\n" => '\\n', '</' => '<\\/' ] ) . $quote;
            }, $code ) ?? $code;
        };
        $run( static function ( string $literal ) use ( $pack, &$hits ): ?string {
            $hits += null === $pack->literal( $literal ) || isset( self::PUNCTUATION[ $literal ] ) ? 0 : 1;
            return null;
        } );
        if ( 0 === $hits ) {
            return $code;
        }
        return $run( static function ( string $literal ) use ( $pack, $text ): ?string {
            $found = $pack->literal( $literal );
            if ( null === $found ) {
                return self::PUNCTUATION[ $literal ] ?? null;
            }
            // 店家填過整句譯文時用店家的；拼接用的片段（前後帶空白）照內建的寫法
            $own = $text( $literal, false );
            return trim( $literal ) === $literal && trim( $found ) === $found ? ( $own ?? $found ) : $found;
        } );
    }

    /**
     * 從 $start 開始的一份 JSON：只替換字句的字串值，其他位元組不動
     *
     * @param bool $attribute JSON 屬性：字典以外，另換 JSON_KEYS、JSON_SUFFIXES 的欄位；腳本：另換帶 TranslatePress 標記的值（用 __() 寫的字）
     * @param bool $texts     整份都是字句
     * @return array{0: string, 1: int, 2: array<string|int, true>}|null 換過的 JSON、原本的結束位置、全部的鍵；不是合法 JSON 時回 null
     */
    private function json( string $code, int $start, callable $text, bool $attribute, bool $texts ): ?array {
        $token  = '/\G\s*+(?:("(?:[^"\\\\]++|\\\\.)*+")|([{}\[\]:,])|(?:-?\d[\d.eE+\-]*+|true|false|null))/s';
        $stack  = [];
        $out    = '';
        $cursor = $start;
        $at     = $start;
        $key    = null;
        $keys   = [];
        do {
            if ( 1 !== preg_match( $token, $code, $m, PREG_OFFSET_CAPTURE, $at ) ) {
                return null;
            }
            $at     = $m[0][1] + strlen( $m[0][0] );
            $top    = count( $stack ) - 1;
            $string = $m[1][0] ?? '';
            $mark   = $m[2][0] ?? '';
            if ( '{' === $mark || '[' === $mark ) {
                $group   = $top < 0 ? $texts : ( $stack[ $top ]['texts'] || in_array( $key, self::TEXT_GROUPS, true ) );
                $stack[] = [ 'object' => '{' === $mark, 'texts' => $group, 'key' => '{' === $mark ];
                $key     = null;
            } elseif ( '}' === $mark || ']' === $mark ) {
                array_pop( $stack );
                $key = null;
            } elseif ( $top < 0 ) {
                return null;
            } elseif ( ',' === $mark ) {
                $stack[ $top ]['key'] = $stack[ $top ]['object'];
                $key                  = null;
            } elseif ( ':' === $mark ) {
                $stack[ $top ]['key'] = false;
            } elseif ( '' !== $string ) {
                if ( $stack[ $top ]['key'] ) {
                    $key                   = json_decode( $string );
                    $keys[ (string) $key ] = true;
                } elseif ( $stack[ $top ]['texts'] || ( $attribute ? self::is_text_key( $key ) : false !== strpos( $string, 'trp-gettext' ) ) ) {
                    $found = $this->json_string( $string, $text );
                    if ( null !== $found ) {
                        $out   .= substr( $code, $cursor, $m[1][1] - $cursor ) . $found;
                        $cursor = $at;
                    }
                }
            }
        } while ( [] !== $stack );

        if ( null === json_decode( substr( $code, $start, $at - $start ) ) ) {
            return null;
        }
        return [ $out . substr( $code, $cursor, $at - $cursor ), $at, $keys ];
    }

    /**
     * @param mixed $key
     */
    private static function is_text_key( $key ): bool {
        if ( ! is_string( $key ) ) {
            return false;
        }
        foreach ( self::JSON_SUFFIXES as $suffix ) {
            if ( str_ends_with( $key, $suffix ) ) {
                return true;
            }
        }
        return in_array( $key, self::JSON_KEYS, true );
    }

    /**
     * 一個 JSON 字串的譯文（含引號）；沒有譯文回 null。TranslatePress 的 gettext 標記一起拿掉
     */
    private function json_string( string $token, callable $text ): ?string {
        $value = json_decode( $token );
        if ( ! is_string( $value ) || ! YSTPAddonsBuiltinPack::has_chinese( $value ) ) {
            return null;
        }
        $plain = (string) preg_replace( self::TAG, '', $value );
        $found = $text( $plain, false );
        if ( null === $found && false !== strpos( $plain, '<' ) ) {
            $nodes = $this->text_nodes( $plain, $text );
            $found = $nodes === $plain ? null : $nodes;
        }
        return null === $found ? null : (string) json_encode( $found, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }
}
