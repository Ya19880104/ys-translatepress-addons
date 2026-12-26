<?php
/**
 * 內建譯文的比對
 *
 * 給一段中文，回傳內建的譯文；沒有收錄回 null。只做字串比對，不碰 WordPress、TranslatePress 與資料庫。
 *
 * 比對順序：
 * 1. 整段相同（含前後空白；腳本拼接用的片段，前後空白是原文的一部分）
 * 2. 去掉前後空白、中間的換行與連續空白當成一個空白
 * 3. 有佔位符的原文（%s、%d、%1$s、{name}）對代入值之後的句子，例：「共 %d 件」對「共 3 件」；代入值照原樣帶進譯文，
 *    代入值本身是中文時先問 $names（店家在 TranslatePress 的譯文）、再查內建譯文
 * 4. HTML 實體解回再比一次（頁面上的寫法），譯文轉回頁面上的寫法
 * 5. 多行逐行比、多句接在一起的逐句比；每一行、每一句都要有譯文才算
 *
 * 同樣的字可能是 YS CART 輸出的，也可能是店家自己寫的，所以依字的來源分三種比對條件：
 * - CODE：確定是 YS CART 的程式輸出（gettext 標記、腳本字典）。代入值沒有譯文時照原文帶入
 * - RESPONSE：YS CART 的 REST 回應。中文少的句型（例「加入%s」），代入值要有譯文才算
 * - PAGE：整頁文字，分不出來源。中文少的句型只認代入值是數字、金額、日期、括號裡或 # 後面的代碼，或店家在 TranslatePress
 *   翻過的名稱（「」包住的，或三個字以上）；中文多的句型，代入值是中文時要有譯文才算
 * - LABEL：YS CART 用固定字接上名稱或優惠碼的欄位（套組標頭、折扣列名稱；呼叫的一方已經認出是哪個欄位）。只比 LABELS 這幾種句型，
 *   名稱不查、不翻，在結果裡以 SEPARATOR 隔開，由呼叫的一方交給 TranslatePress
 *
 * 只有標點、沒有中文的句型（「%1$s：%2$s」「%1$s ×%2$d」）用來拆口味清單這類「名稱：內容」：中文的代入值全部有譯文才算，整頁文字不比。
 *
 * 譯文裡的「 || 」分開單數與複數：第一個數字是 1 時用前面那句，其他（含還沒代入值的原句）用後面那句。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsBuiltinPack {

    public const CODE     = 'code';
    public const RESPONSE = 'response';
    public const PAGE     = 'page';
    public const LABEL    = 'label';

    /** LABEL 的結果依序是固定字、名稱、固定字，中間用這個字元隔開（私用區，頁面文字不會有）；沒有名稱時後兩段是空的 */
    public const SEPARATOR = "\u{E000}";

    /**
     * LABEL 認的句型 => 放名稱的佔位符；空字串＝代入的是優惠碼（顧客要照著輸入，一律照原字，和固定字併成一段）
     */
    private const LABELS = [
        '【套組】%s'                                      => '1',
        '【套組】%1$s × %2$d 組'                          => '1',
        '【套組】%1$s × %2$d 組　套組價 %3$s（省 %4$s）'     => '1',
        '【一起購買】%1$s × %2$d 組'                      => '1',
        '【一起購買】%1$s × %2$d 組　套組價 %3$s（省 %4$s）' => '1',
        '【連動組合】%s'                                  => '1',
        '【連動組合】%1$s　省 %2$s'                       => '1',
        '套組優惠：%s'                                    => '1',
        '優惠促銷：%s'                                    => '1',
        '會員折扣：%s'                                    => '1',
        '折扣：%s'                                        => '1',
        '免運：%s'                                        => '1',
        '優惠券：%s'                                      => '',
        '免運券：%s'                                      => '',
        '免運優惠券：%s'                                  => '',
        '優惠券免運：%s'                                  => '',
        '優惠碼：%s'                                      => '',
        '優惠碼（%s）'                                    => '',
        '優惠券折扣（%s）'                                => '',
        '免運費（%s）'                                    => '',
    ];

    /** 單數與複數譯文的分隔 */
    private const PLURAL = ' || ';

    /** 超過這個長度（位元組）的文字不比對：店家寫的長文 */
    private const MAX_LENGTH = 4000;

    /** 句型裡佔位符以外的中文少於這個字數時，比對條件較嚴 */
    private const SHORT = 4;

    /** 中文少的句型在整頁文字裡，代入值至少要這麼多個字才查店家的譯文（避開「加入我們」） */
    private const NAME = 3;

    /** 代入值再翻的層數上限 */
    private const MAX_DEPTH = 4;

    /** 佔位符：%s、%d、%1$s、%%、{name}、{/name} */
    private const PLACEHOLDER = '/%(?:(\d+)\$)?([sd])|%%|\{(\/?[a-zA-Z_]+)\}/';

    /** 文字裡有標籤時，代入值的比對樣式換成：標籤當一個整體，不從中間切開（樣式裡的固定字都跳脫過，不會換到） */
    private const WHOLE_TAGS = [
        '.+?)' => '(?:[^<]|<[^<>]*>|<(?![^<>]*>))+?)',
        '.*?)' => '(?:[^<]|<[^<>]*>|<(?![^<>]*>))*?)',
    ];

    /** 切標籤；帶 data-no-translation 的元素（顧客的姓名、單號）連內容當成一個標籤，裡面的字不翻 */
    public const TAGS = '/(<[^>]*\sdata-no-translation(?=[\s=>])[^>]*>[^<]*<\/[a-z0-9]+>|<[^>]+>)/i';

    /** 好幾項接成一個代入值時中間的標點 => 英文的寫法 */
    private const LISTS = [ '；' => '; ', '，' => ', ', '、' => ', ' ];

    /** 中文字（不用 \p{Han}：較新的 PCRE 把「」、。也算進去，各 PHP 版本結果不同） */
    private const HAN = '\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}\x{20000}-\x{3FFFF}';

    /** 中文字或全形標點 */
    private const CHINESE = '/[' . self::HAN . '\x{3000}-\x{303F}\x{FF00}-\x{FFEF}]/u';

    /** 數字、金額、日期、百分比 */
    private const NUMERIC = '/^(?:NT\$|US\$|HK\$|[\d\s.,:\/~%+×\-()$€£¥])*\d(?:[\d\s.,:\/~%+×\-()])*$/u';

    /** 句子裡金額前的「$」（US$、NT$ 的不算）、「NT$」：YS CART 3.0.7 起在翻譯頁把整句的「$」換成「NT$」 */
    private const DOLLAR    = '/(?<![A-Za-z$])\$(?=[%\d{])/';
    private const NT_DOLLAR = '/(?<![A-Za-z$])NT\$(?=[%\d{])/';

    /** 括號裡、# 後面，或「優惠券：」「免運券：」後面的代碼（優惠碼、訂單編號） */
    private const CODE_VALUE = '/^[A-Za-z0-9][A-Za-z0-9_\-]*$/';

    /** 可以是空的代入值（句子中間可有可無的訂單編號） */
    private const OPTIONAL = [ 'ref', 'lead' ];

    /** 分不出是不是 YS CART 的字：整頁文字不比（只有標點的也一樣） */
    private const CODE_ONLY = [
        '日' => true, '週' => true, '月' => true, '年' => true, '天' => true, '起' => true, '及' => true, ' 次。' => true,
        '份' => true, '%1$d 份' => true, '第 %1$d 份' => true, '杯' => true, '%1$d 杯' => true, '第 %1$d 杯' => true, '桶' => true, '%1$d 桶' => true, '第 %1$d 桶' => true,
    ];

    /** @var array<string, string> 原文 => 譯文 */
    private array $strings;

    /** @var array<string, string>|null 中間有換行或連續空白的原文：收斂後的寫法 => 原文 */
    private ?array $collapsed = null;

    /** @var list<array{regex: string, probe: string, keys: list<string>, enclosed: list<bool>, han: int, length: int, digits: int, original: string, nt: bool}>|null 句型，字多的在前 */
    private ?array $patterns = null;

    /**
     * @param array<mixed> $strings 原文 => 譯文
     */
    public function __construct( array $strings ) {
        $this->strings = array_filter( $strings, static fn( $value ) => is_string( $value ) && '' !== $value );
    }

    /**
     * 有沒有中文字或全形標點（沒有就不用比對）
     */
    public static function has_chinese( string $text ): bool {
        return 1 === preg_match( self::CHINESE, $text );
    }

    /**
     * 金額前的「$」換成「NT$」
     */
    public static function with_nt( string $text ): string {
        return (string) preg_replace( self::DOLLAR, 'NT$0', $text );
    }

    /**
     * 金額前的「NT$」換回「$」：收錄的句子與店家以前填的譯文都是用「$」對的
     */
    public static function without_nt( string $text ): string {
        return (string) preg_replace( self::NT_DOLLAR, '$', $text );
    }

    /**
     * 一段文字的內建譯文；沒有收錄回 null
     *
     * @param string        $text  原文
     * @param string        $mode  CODE、RESPONSE、PAGE、LABEL（見檔頭）
     * @param callable|null $names function( string $value ): ?string 代入值在店家字串表的譯文
     */
    public function translate( string $text, string $mode, ?callable $names = null ): ?string {
        if ( '' === $text || strlen( $text ) > self::MAX_LENGTH || ! self::has_chinese( $text ) ) {
            return null;
        }
        return self::LABEL === $mode ? $this->label( $text ) : $this->whole( $text, $mode, $names, 0 );
    }

    /**
     * 整段完全相同（含前後空白）才算的譯文：給腳本裡的字面字用，不比句型
     */
    public function literal( string $text ): ?string {
        return isset( $this->strings[ $text ] ) ? $this->plural_of( $text ) : null;
    }

    /**
     * 收錄的全部原文
     *
     * @return list<string>
     */
    public function originals(): array {
        return array_map( 'strval', array_keys( $this->strings ) );
    }

    /**
     * 拆出句型裡代入的值，例：「您好，王小明」對「您好，%s」→ 王小明；好幾個句型都對得上時全部列出。只有標點的句型不算
     *
     * @return list<string>
     */
    public function values( string $text ): array {
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        if ( '' === $text || strlen( $text ) > self::MAX_LENGTH || ! self::has_chinese( $text ) ) {
            return [];
        }
        $out = [];
        foreach ( $this->patterns() as $pattern ) {
            if ( $pattern['han'] > 0 && ( '' === $pattern['probe'] || false !== strpos( $text, $pattern['probe'] ) ) && 1 === preg_match( $pattern['regex'], $text, $m ) ) {
                array_push( $out, ...array_slice( $m, 1 ) );
            }
        }
        return $out;
    }

    /**
     * 收錄的句型裡，這段文字對得上的那一句與代入值，例：「共 3 件」→ [ '共 %d 件', [ '3' ] ]；整句就是收錄的原文、或沒有對得上的時回 null。
     * 只認 sprintf 的佔位符（%s、%1$d）；代入值照句型裡出現的先後
     *
     * @return array{0: string, 1: list<string>}|null
     */
    public function template( string $text ): ?array {
        if ( isset( $this->strings[ $text ] ) || strlen( $text ) > self::MAX_LENGTH || ! self::has_chinese( $text ) ) {
            return null;
        }
        $flat = (string) preg_replace( '/\s+/u', ' ', $text );
        foreach ( $this->patterns() as $pattern ) {
            if ( $pattern['han'] > 0 && false === strpos( $pattern['original'], '{' ) && ( '' === $pattern['probe'] || false !== strpos( $flat, $pattern['probe'] ) ) && 1 === preg_match( self::spaced( $pattern['regex'] ), $text, $m ) ) {
                return [ $pattern['original'], array_slice( $m, 1 ) ];
            }
        }
        return null;
    }

    /**
     * LABEL：固定字換成譯文，名稱原樣隔開；不是 LABELS 的句型時回 null
     */
    private function label( string $text ): ?string {
        foreach ( $this->patterns() as $pattern ) {
            $name = self::LABELS[ $pattern['original'] ] ?? null;
            if ( null === $name || 1 !== preg_match( self::spaced( $pattern['regex'] ), $text, $m ) ) {
                continue;
            }
            // 整句另外收錄的（會員折扣：會員等級折扣）照整句
            if ( isset( $this->strings[ $text ] ) ) {
                return $this->plural_of( $text ) . self::SEPARATOR . self::SEPARATOR;
            }
            $values = array_combine( $pattern['keys'], array_slice( $m, 1 ) );
            if ( '' === $name ) {
                return $this->fill( $pattern, $m, $values ) . self::SEPARATOR . self::SEPARATOR;
            }
            $values[ $name ] = self::SEPARATOR . $values[ $name ] . self::SEPARATOR;
            return $this->fill( $pattern, $m, $values );
        }
        return null;
    }

    /**
     * 比對樣式的空白已經收斂成一個半形空白；換成任何空白都算，沒收斂過的文字就能直接比，代入值保持原字
     */
    private static function spaced( string $regex ): string {
        return str_replace( ' ', '\s+', $regex );
    }

    private function whole( string $text, string $mode, ?callable $names, int $depth ): ?string {
        $exact = $this->exact( $text, $mode );
        if ( null !== $exact ) {
            return $exact;
        }

        if ( 1 !== preg_match( '/^(\s*)(.*?)(\s*)$/su', $text, $m ) || '' === $m[2] ) {
            return null;
        }
        $core  = (string) preg_replace( '/\s+/u', ' ', $m[2] );
        $found = $this->sentence( $core, $mode, $names, $depth, false )
            ?? $this->decoded( $core, $mode, $names, $depth )
            ?? $this->parts( $m[2], $mode, $names, $depth )
            ?? ( self::PAGE === $mode ? null : $this->pattern( $core, $mode, $names, $depth, true ) );
        return null === $found ? null : $m[1] . $found . $m[3];
    }

    /**
     * 整段相同；金額寫「NT$」的，和收錄的「$」是同一句
     */
    private function exact( string $text, string $mode ): ?string {
        $plain = isset( $this->strings[ $text ] ) ? $text : self::without_nt( $text );
        if ( $plain !== $text ) {
            $found = isset( $this->strings[ $plain ] ) ? $this->exact( $plain, $mode ) : null;
            return null === $found ? null : self::with_nt( $found );
        }
        if ( ! isset( $this->strings[ $text ] )
            || ( self::PAGE === $mode && ( isset( self::CODE_ONLY[ $text ] ) || 1 !== preg_match( '/[' . self::HAN . ']/u', $text ) ) ) ) {
            return null;
        }
        return $this->plural_of( $text );
    }

    /**
     * 整句收錄的譯文：有單複數時用複數（這時還沒代入值）
     */
    private function plural_of( string $original ): string {
        $forms = explode( self::PLURAL, $this->strings[ $original ] );
        return end( $forms );
    }

    /**
     * 一句（前後沒有空白、中間空白已收斂）：先比整句，再比句型
     */
    private function sentence( string $text, string $mode, ?callable $names, int $depth, bool $loose ): ?string {
        $exact = $this->exact( $text, $mode );
        if ( null !== $exact ) {
            return $exact;
        }
        if ( null === $this->collapsed ) {
            $this->collapsed = [];
            foreach ( $this->strings as $original => $unused ) {
                $original = (string) $original;
                if ( 1 === preg_match( '/\S(?:[^\S ]|\s{2,})\S/u', $original ) ) {
                    $this->collapsed[ (string) preg_replace( '/\s+/u', ' ', $original ) ] = $original;
                }
            }
        }
        if ( isset( $this->collapsed[ $text ] ) ) {
            return $this->plural_of( $this->collapsed[ $text ] );
        }
        return $this->pattern( $text, $mode, $names, $depth, $loose );
    }

    /**
     * 頁面上的寫法：HTML 實體解回再比，譯文轉回頁面上的寫法
     */
    private function decoded( string $text, string $mode, ?callable $names, int $depth ): ?string {
        if ( false === strpos( $text, '&' ) || false !== strpos( $text, '<' ) ) {
            return null;
        }
        $plain = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        if ( $plain === $text ) {
            return null;
        }
        $resolve = null === $names ? null : static function ( string $value ) use ( $names ): ?string {
            $found = $names( htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) );
            return null === $found ? null : html_entity_decode( $found, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        };
        $found = $this->sentence( $plain, $mode, $resolve, $depth, false );
        return null === $found ? null : htmlspecialchars( $found, ENT_QUOTES, 'UTF-8' );
    }

    /**
     * 多行逐行、多句逐句；每一段都有譯文才回傳
     */
    private function parts( string $text, string $mode, ?callable $names, int $depth ): ?string {
        $lines = preg_split( '/(\s*\n\s*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( is_array( $lines ) && count( $lines ) > 1 ) {
            $out = '';
            foreach ( $lines as $i => $line ) {
                $done = 1 === $i % 2 ? $line : $this->part( $line, $mode, $names, $depth );
                if ( null === $done ) {
                    $out = null;
                    break;
                }
                $out .= $done;
            }
            if ( null !== $out ) {
                return $out;
            }
            $text = (string) preg_replace( '/\s+/u', ' ', $text );
        }

        $sentences = preg_split( '/(?<=[。！？])\s*(?=\S)/u', $text );
        if ( ! is_array( $sentences ) || count( $sentences ) < 2 ) {
            return null;
        }
        $out = [];
        foreach ( $sentences as $sentence ) {
            $done = $this->sentence( $sentence, $mode, $names, $depth, false ) ?? $this->decoded( $sentence, $mode, $names, $depth );
            if ( null === $done ) {
                return null;
            }
            $out[] = trim( $done );
        }
        return implode( ' ', $out );
    }

    /**
     * 一行：沒有中文的照原樣，有中文的要有譯文
     */
    private function part( string $line, string $mode, ?callable $names, int $depth ): ?string {
        if ( '' === $line || ! self::has_chinese( $line ) ) {
            return $line;
        }
        return $this->sentence( $line, $mode, $names, $depth, false )
            ?? $this->decoded( $line, $mode, $names, $depth )
            ?? $this->parts( $line, $mode, $names, $depth );
    }

    /**
     * 句型比對
     *
     * $loose＝false 時，沒有譯文的中文代入值裡不可以有句號或跨引號（通常是好幾句接在一起，該逐句比）。
     */
    private function pattern( string $text, string $mode, ?callable $names, int $depth, bool $loose ): ?string {
        $html = false !== strpos( $text, '<' );
        foreach ( $this->patterns() as $pattern ) {
            if ( '' !== $pattern['probe'] && false === strpos( $text, $pattern['probe'] ) ) {
                continue;
            }
            if ( self::PAGE === $mode && ( 0 === $pattern['han'] || isset( self::CODE_ONLY[ $pattern['original'] ] ) ) ) {
                continue;
            }
            if ( 1 !== preg_match( $html ? strtr( $pattern['regex'], self::WHOLE_TAGS ) : $pattern['regex'], $text, $m ) ) {
                continue;
            }
            $values = [];
            foreach ( $pattern['keys'] as $i => $key ) {
                // 有一個不行也問完其他的：呼叫的一方先走一遍收集要查的名稱，再一次查完
                $values[ $key ] = $this->value( $m[ $i + 1 ] ?? '', $pattern, $i, $mode, $names, $depth, $loose );
            }
            if ( ! in_array( null, $values, true ) ) {
                return $this->fill( $pattern, $m, $values );
            }
        }
        return null;
    }

    /**
     * 一個代入值在譯文裡的寫法；這個代入值不該套用這個句型時回 null
     *
     * @param array{han: int, enclosed: list<bool>} $pattern
     */
    private function value( string $value, array $pattern, int $index, string $mode, ?callable $names, int $depth, bool $loose ): ?string {
        $short = $pattern['han'] < self::SHORT;
        if ( self::PAGE === $mode && $short ) {
            if ( 1 === preg_match( self::NUMERIC, $value ) ) {
                return $value;
            }
            if ( ( $pattern['enclosed'][ $index ] || str_ends_with( $pattern['original'], '券：%s' ) ) && 1 === preg_match( self::CODE_VALUE, $value ) ) {
                return $value;
            }
            return null !== $names && ( $pattern['enclosed'][ $index ] || (int) preg_match_all( '/./u', trim( $value ) ) >= self::NAME ) ? $names( trim( $value ) ) : null;
        }
        if ( ! self::has_chinese( $value ) ) {
            return $value;
        }

        $done = $depth < self::MAX_DEPTH ? $this->nested( $value, $names, $depth + 1 ) : null;
        if ( null !== $done ) {
            return $done;
        }
        if ( self::PAGE === $mode || 0 === $pattern['han'] || ( self::RESPONSE === $mode && $short ) ) {
            return null;
        }
        return $loose || 1 !== preg_match( '/[。！？\n]|」.*「|』.*『/u', $value ) ? $value : null;
    }

    /**
     * 中文代入值的譯文：店家字串表 → 含標籤的逐段；沒有標籤的查內建 → 用標點接起來的逐項
     */
    private function nested( string $value, ?callable $names, int $depth ): ?string {
        $trimmed = trim( $value );
        $found   = null !== $names ? $names( $trimmed ) : null;
        if ( ! is_string( $found ) || '' === trim( $found ) ) {
            if ( false !== strpos( $trimmed, '<' ) ) {
                $found = $this->each( preg_split( self::TAGS, $trimmed, -1, PREG_SPLIT_DELIM_CAPTURE ), '', $names, $depth );
            } else {
                $found = $this->whole( $trimmed, self::RESPONSE, $names, $depth );
                foreach ( self::LISTS as $mark => $glue ) {
                    // 整串比到了但還有中文：句型把前一句的結尾當成後一句的，或名稱沒有譯文；每一項都有譯文時改用逐項的
                    if ( ( null === $found || self::has_chinese( $found ) ) && false !== strpos( $trimmed, $mark ) ) {
                        $found = $this->each( explode( $mark, $trimmed ), $glue, $names, $depth ) ?? $found;
                    }
                }
            }
        }
        return null === $found ? null : str_replace( $trimmed, $found, $value );
    }

    /**
     * 逐段翻譯再接起來；有一段中文沒有譯文就回 null
     *
     * @param list<string>|false $parts
     */
    private function each( $parts, string $glue, ?callable $names, int $depth ): ?string {
        if ( ! is_array( $parts ) || count( $parts ) < 2 || $depth > self::MAX_DEPTH ) {
            return null;
        }
        foreach ( $parts as $i => $part ) {
            if ( '' !== $part && '<' !== $part[0] && self::has_chinese( $part ) ) {
                $parts[ $i ] = $this->nested( $part, $names, $depth + 1 );
            }
        }
        return in_array( null, $parts, true ) ? null : implode( $glue, $parts );
    }

    /**
     * 把代入值放進譯文
     *
     * @param array{keys: list<string>, original: string, nt: bool} $pattern
     * @param array<int, string>                                    $matches 比對到的原值
     * @param array<string, string>                                 $values  佔位符 => 譯文裡的寫法
     */
    private function fill( array $pattern, array $matches, array $values ): string {
        $words = $this->strings[ $pattern['original'] ];
        $forms = explode( self::PLURAL, $pattern['nt'] ? self::with_nt( $words ) : $words );
        if ( count( $forms ) > 1 ) {
            $count = null;
            foreach ( $pattern['keys'] as $i => $key ) {
                // 數字可能包在標籤裡：<strong>1</strong> 筆
                $raw = strip_tags( $matches[ $i + 1 ] ?? '' );
                if ( 1 === preg_match( '/^[\d,]+$/', $raw ) ) {
                    $count = $raw;
                    break;
                }
            }
            $forms = [ '1' === $count ? $forms[0] : $forms[1] ];
        }

        $next = 0;
        $out  = (string) preg_replace_callback( self::PLACEHOLDER, static function ( array $m ) use ( &$next, $values, $forms ): string {
            if ( '%%' === $m[0][0] ) {
                return '%';
            }
            $key   = isset( $m[3] ) && '' !== $m[3][0] ? $m[3][0] : ( '' !== $m[1][0] ? $m[1][0] : (string) ++$next );
            $value = $values[ $key ] ?? $m[0][0];
            // 句子中間的「Every month」開頭改小寫
            return $m[0][1] > 0 && 0 === strncmp( $value, 'Every ', 6 ) && 1 === preg_match( '/[\p{L},(]\s*$/u', substr( $forms[0], 0, $m[0][1] ) ) ? lcfirst( $value ) : $value;
        }, $forms[0], -1, $unused, PREG_OFFSET_CAPTURE );
        return (string) preg_replace( [ '/ {2,}/', '/ ,/' ], [ ' ', ',' ], $out );
    }

    /**
     * 有佔位符的原文編成比對樣式（用到時才編一次）；佔位符以外字多的在前，一樣多時 %d 在 %s 前。
     * 只有標點的排最後，沒有數量的在前、短的在前：「大杯：每組 原味 ×2」先拆「：」再拆數量，「大杯：起司（季節限定）」先拆「：」再拆括號
     * 有金額的句子多一份「NT$」的寫法
     *
     * @return list<array{regex: string, probe: string, keys: list<string>, enclosed: list<bool>, han: int, length: int, digits: int, original: string, nt: bool}>
     */
    private function patterns(): array {
        if ( null !== $this->patterns ) {
            return $this->patterns;
        }
        $list = [];
        foreach ( $this->strings as $original => $unused ) {
            $original = (string) $original;
            foreach ( array_unique( [ $original, self::with_nt( $original ) ] ) as $written ) {
                $compiled = $this->compile( $written );
                if ( null !== $compiled ) {
                    $list[] = [ 'original' => $original, 'nt' => $written !== $original ] + $compiled;
                }
            }
        }
        $order = static fn( array $p ): array => $p['han'] > 0 ? [ 1, $p['length'], $p['digits'] ] : [ 0, -$p['digits'], -$p['length'] ];
        usort( $list, static fn( $a, $b ) => $order( $b ) <=> $order( $a ) );
        return $this->patterns = $list;
    }

    /**
     * 一句有佔位符的原文；沒有代入值、或佔位符以外只有空白與英數字時回 null
     *
     * @return array{regex: string, probe: string, keys: list<string>, enclosed: list<bool>, han: int, length: int, digits: int}|null
     */
    private function compile( string $original ): ?array {
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $original ) );
        if ( ! preg_match_all( self::PLACEHOLDER, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return null;
        }

        $regex    = '';
        $literals = [];
        $keys     = [];
        $enclosed = [];
        $cursor   = 0;
        $next     = 0;
        foreach ( $found as $m ) {
            [ $token, $offset ] = $m[0];
            $literal            = substr( $text, $cursor, $offset - $cursor );
            $cursor             = $offset + strlen( $token );
            $literals[]         = $literal;
            if ( '%%' === $token ) {
                $regex .= preg_quote( $literal, '/' ) . '%';
                continue;
            }
            $name = isset( $m[3] ) && '' !== $m[3][0] ? $m[3][0] : '';
            $key  = '' !== $name ? $name : ( isset( $m[1] ) && '' !== $m[1][0] ? $m[1][0] : (string) ++$next );

            // 「星期」跟著代入值一起查，例：星期五 → Fri
            $weekday = str_ends_with( $literal, '星期' );
            $regex  .= preg_quote( $weekday ? substr( $literal, 0, -strlen( '星期' ) ) : $literal, '/' );
            $seen    = array_search( $key, $keys, true );
            if ( false !== $seen ) {
                $regex .= '\\' . ( $seen + 1 );
                continue;
            }

            if ( '' !== $name && ( '/' === $name[0] || str_contains( $text, "{/{$name}}" ) ) ) {
                $value = '/' === $name[0] ? '<\/[a-z]+>' : '<[a-z][^>]*>';
            } elseif ( isset( $m[2] ) && 'd' === $m[2][0] ) {
                $value = '-?\d[\d,]*';
            } else {
                $value = ( $weekday ? '星期' : '' ) . ( in_array( $name, self::OPTIONAL, true ) ? '.*?' : '.+?' );
            }
            $regex     .= "({$value})";
            $keys[]     = $key;
            $after      = substr( $text, $cursor );
            $enclosed[] = ( 1 === preg_match( '/[（(「〈]$/u', $literal ) && 1 === preg_match( '/^[）)」〉]/u', $after ) ) || ( str_ends_with( $literal, '#' ) && 1 === preg_match( '/^(?:\s|$)/', $after ) );
        }
        $tail       = substr( $text, $cursor );
        $regex     .= preg_quote( $tail, '/' );
        $literals[] = $tail;
        $all        = implode( '', $literals );
        $han        = (int) preg_match_all( '/[' . self::HAN . ']/u', $all );
        if ( ( 0 === $han && 1 !== preg_match( '/[^\sA-Za-z0-9]/u', $all ) ) || [] === $keys || count( $keys ) > 9 ) {
            return null;
        }

        // 最長的固定字當前置條件：文字裡沒有這幾個字就不用跑樣式（「星期」可能併進代入值，但一定還在文字裡）
        usort( $literals, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
        return [
            'regex'    => '/^' . $regex . '$/u',
            'probe'    => $literals[0],
            'keys'     => $keys,
            'enclosed' => $enclosed,
            'han'      => $han,
            'length'   => strlen( $all ),
            'digits'   => substr_count( $regex, '(-?\d' ),
        ];
    }
}
