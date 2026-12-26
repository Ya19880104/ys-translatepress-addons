<?php
/**
 * 顧客資料不存進 TranslatePress 的字串表
 *
 * TranslatePress 會把頁面、動態內容、信件裡沒看過的字都存進字串表，開了自動翻譯還會送去翻譯服務。會員中心、訂單頁、
 * 感謝頁、訂單信裡的姓名、電話、Email、地址、訂單編號也會被存進去。YS CART 3.0.6 起在頁面上標了不翻譯的標記，
 * 這裡是第二層：舊版 YS CART 的頁面、以及不帶標記的信件，也不存。
 *
 * 三條路最後都由 TranslatePress 的 process_strings() 查字串表、再把查不到的字存進去：頁面（含 REST 回應）、
 * 動態內容改走 admin-ajax 時、wp_mail 的主旨與內容。這裡掛在查詢結果上（trp_get_existing_translations），
 * 查不到、又含有顧客資料的字，補一筆「譯文是空的」的結果：TranslatePress 就照原文顯示，不新增、也不送自動翻譯。
 * 已經有譯文的字（店家填過的、內建譯文補上的，例如「您好，%s」）照常使用。
 *
 * 哪些算顧客資料：
 * - 登入中的會員：帳號的姓名與 Email、YS CART 顧客資料、收件地址簿（後台人員除外：名稱常常就是店名，擋掉會翻不到店名）
 * - 這次內容裡出現的訂單編號查到的訂單：姓名、電話、Email、地址、顧客備註、發票抬頭與載具、統一編號、物流單號
 * - 寄信時：收件人的會員資料
 * - 寫法就看得出來的：Email（網站與商店自己的除外）、遮蔽過的姓名、Email、卡號與帳號（王＊明、***@example.com、****1234）
 *
 * 只有金額的字（NT$990）也走同一條路：每個不同的金額、每種語言都會存一筆，開了自動翻譯還會逐一送出去。
 * 「$990」TranslatePress 本來就不收；YS CART 3.0.7 起翻譯頁寫「NT$990」，它看到英文字母就收。
 *
 * 翻譯編輯器預覽：店家可能要翻含有客服信箱的句子，所以只擋前三種；擋的字不列入可點選翻譯的清單。
 * 濾器 ys_tp_is_personal_text 可以改變單一段文字的判斷；ys_tp_personal_data_guard 回傳 false 關掉整個功能。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsPersonalData {

    /**
     * 遮蔽過的姓名（王＊明、J＊＊n；「長＊寬」這類尺寸不算）、Email（***@…）、卡號與帳號（****1234、＊＊＊45）
     *
     * 數字後面接著字的（●●50 元、**24小時出貨）是商品文字；四個以上的符號加四位數才一律當成卡號。
     */
    private const MASKED = '/(?<![\p{L}\p{N}＊])(?![長寬高深厚徑LWHD]＊[長寬高深厚徑LWHD](?!\p{L}))\p{L}＊+\p{L}?(?![\p{L}\p{N}＊])'
        . '|\*@|[*＊•●]{4,}\s?\d{4}(?!\d)|[*＊•●]{2,}\s?\d{2,5}(?!\s?[\p{L}\p{N}%％])/u';

    /** 只有幣別和數字：NT$990、−$110、NT$480 – NT$990、USD 12.50 */
    private const AMOUNT = '/^(?=.*\d)(?=.*(?:[$€£¥]|[A-Z]{3}))(?:(?:NT|US|HK|SG|AU|CA|NZ)(?=\$)|\b(?:TWD|NTD|USD|HKD|MOP|CNY|JPY|KRW|EUR|GBP|SGD|MYR|THB|VND|PHP|IDR|AUD|CAD|NZD)\b|[^\p{L}])+$/su';

    /** 一次最多拿幾個像訂單編號的字去查 */
    private const MAX_TOKENS = 300;

    /** 一次最多讀幾張訂單 */
    private const MAX_ORDERS = 50;

    /** 欄位種類：名稱、代碼類（含有就算） */
    private const NAME = 2;

    /** 欄位種類：備註（短的要整段相同才算，避免「謝謝」這類字） */
    private const NOTE = 4;

    /** TranslatePress「機器翻譯」的狀態值（取不到元件常數時用） */
    private const STATUS_MACHINE = 1;

    private const CUSTOMER_FIELDS = [
        'member_no', 'display_name', 'email', 'phone', 'id_number', 'referral_code',
        'billing_name', 'billing_phone', 'billing_email', 'billing_address', 'billing_address2',
        'shipping_name', 'shipping_phone', 'shipping_address', 'shipping_address2',
    ];

    private const ADDRESS_FIELDS = [ 'recipient_name', 'phone', 'address', 'address2' ];

    private const ORDER_FIELDS = [
        'order_number', 'tracking_number',
        'orderer_name', 'orderer_phone', 'orderer_email',
        'billing_name', 'billing_phone', 'billing_email', 'billing_address', 'billing_address2',
        'shipping_name', 'shipping_phone', 'shipping_address', 'shipping_address2',
        'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name',
    ];

    /** @var array<string, int> 顧客資料 => 欄位種類 */
    private array $known = [];

    /** @var array<string, true> 顧客資料裡的電話、統編等：只留數字的末九碼 */
    private array $digits = [];

    /** @var list<string>|null 由 $known 編成的比對樣式（null＝要重編） */
    private ?array $patterns = null;

    /** @var array<string, true> 查過的訂單編號 */
    private array $tokens = [];

    /** @var array<string, true> 讀過的會員（user:編號、email:位址） */
    private array $people = [];

    /** 正在翻譯的整份內容（還沒找過訂單編號） */
    private string $content = '';

    /** 正在寄的信的收件人 */
    private string $recipient = '';

    /** @var list<string>|null 網站與商店自己的 Email（小寫） */
    private static ?array $site_emails = null;

    public function boot(): void {
        add_filter( 'trp_before_translate_content', [ $this, 'note_content' ], 5 );
        // 40：排在店家的 Gettext 譯文（20）、內建譯文（30）之後
        add_filter( 'trp_get_existing_translations', [ $this, 'withhold' ], 40, 4 );
        add_filter( 'trp_translateable_strings', [ $this, 'skip_in_editor' ], 40 );
        // TranslatePress 翻信掛在 1
        add_filter( 'wp_mail', [ $this, 'note_recipient' ], 0 );
        add_filter( 'wp_mail', [ $this, 'forget_recipient' ], PHP_INT_MAX );
    }

    /**
     * trp_before_translate_content：記下整份內容，需要時從裡面找訂單編號
     *
     * @param mixed $output
     * @return mixed
     */
    public function note_content( $output ) {
        $this->content = is_string( $output ) ? $output : '';
        return $output;
    }

    /**
     * wp_mail（TranslatePress 翻信之前）
     *
     * @param mixed $args
     * @return mixed
     */
    public function note_recipient( $args ) {
        $to              = is_array( $args ) ? ( $args['to'] ?? '' ) : '';
        $to              = is_array( $to ) ? implode( ',', array_filter( $to, 'is_string' ) ) : $to;
        $this->recipient = is_string( $to ) ? $to : '';
        return $args;
    }

    /**
     * wp_mail（TranslatePress 翻信之後）
     *
     * @param mixed $args
     * @return mixed
     */
    public function forget_recipient( $args ) {
        $this->recipient = '';
        return $args;
    }

    /**
     * trp_get_existing_translations：查不到、又含有顧客資料或只有金額的字，補一筆空譯文
     *
     * @param mixed $dictionary 原文 => 資料列；查詢失敗時是 false
     * @param mixed $query      SQL（不使用）
     * @param mixed $strings    TranslatePress 要查的字串
     * @param mixed $language   語言碼（不使用：顧客資料在哪個語言都不存）
     * @return mixed
     */
    public function withhold( $dictionary, $query = '', $strings = [], $language = '' ) {
        if ( YSTPAddonsStoreTranslations::is_running() || self::is_editor_preview() || ! is_array( $dictionary ) || ! is_array( $strings ) ) {
            return $dictionary;
        }
        $missing = [];
        foreach ( $strings as $string ) {
            if ( ! is_string( $string ) || '' === $string ) {
                continue;
            }
            // 「相似字串共用譯文」找到的是別句話（可能是另一位顧客的電話），一樣當成沒有
            if ( ! isset( $dictionary[ $string ] ) || (string) ( $dictionary[ $string ]->original ?? $string ) !== $string ) {
                $missing[] = $string;
            }
        }
        $amounts = array_filter( $missing, static fn( string $string ): bool => 1 === preg_match( self::AMOUNT, html_entity_decode( $string, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
        foreach ( [ ...$amounts, ...$this->personal( array_diff( $missing, $amounts ), $strings, false ) ] as $string ) {
            $dictionary[ $string ] = (object) [
                'original'   => $string,
                'translated' => '',
                'status'     => $this->status_machine(),
                'block_type' => 0,
            ];
        }
        return $dictionary;
    }

    /**
     * trp_translateable_strings：翻譯編輯器預覽時，含有顧客資料的字不列入可翻譯的清單（列入就會存進字串表）
     *
     * @param mixed $information translateable_strings、nodes，兩個陣列的鍵相同
     * @return mixed
     */
    public function skip_in_editor( $information ) {
        if ( ! self::is_editor_preview() || ! is_array( $information['translateable_strings'] ?? null ) || ! is_array( $information['nodes'] ?? null ) ) {
            return $information;
        }
        $strings  = array_filter( $information['translateable_strings'], 'is_string' );
        $personal = array_flip( $this->personal( array_values( $strings ), $strings, true ) );
        foreach ( $strings as $i => $string ) {
            if ( isset( $personal[ $string ] ) ) {
                unset( $information['translateable_strings'][ $i ], $information['nodes'][ $i ] );
            }
        }
        return $information;
    }

    /**
     * 一批字裡含有顧客資料的
     *
     * @param list<string>  $candidates 要判斷的字
     * @param array<mixed>  $all        同一次處理的全部字（找訂單編號用）
     * @param bool          $known_only 只比對已知的顧客資料，不看寫法
     * @return list<string>
     */
    private function personal( array $candidates, array $all, bool $known_only ): array {
        if ( [] === $candidates || ! apply_filters( 'ys_tp_personal_data_guard', true ) ) {
            return [];
        }
        try {
            $this->collect( $all );
            $out = [];
            foreach ( $candidates as $string ) {
                $plain    = html_entity_decode( $string, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                $personal = $this->is_known( $plain ) || ( ! $known_only && self::looks_personal( $plain ) );
                if ( apply_filters( 'ys_tp_is_personal_text', $personal, $string ) ) {
                    $out[] = $string;
                }
            }
            return $out;
        } catch ( \Throwable $e ) {
            return [];
        }
    }

    /* ───────────── 判斷 ───────────── */

    /**
     * 只看寫法：不是網站自己的 Email、遮蔽過的姓名與帳號
     */
    public static function looks_personal( string $text ): bool {
        return self::is_masked( $text ) || [] !== self::emails( $text );
    }

    /**
     * 文字裡的 Email，網站與商店自己的除外
     *
     * @return list<string>
     */
    public static function emails( string $text ): array {
        if ( false === strpos( $text, '@' ) || ! preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $found ) ) {
            return [];
        }
        return array_values( array_filter( $found[0], static fn( $email ) => ! self::is_site_email( $email ) ) );
    }

    /**
     * 遮蔽過的姓名、Email、卡號與帳號
     */
    public static function is_masked( string $text ): bool {
        return 1 === preg_match( self::MASKED, $text );
    }

    private static function is_site_email( string $email ): bool {
        $email = strtolower( $email );
        $host  = (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
        return in_array( $email, self::site_emails(), true ) || ( '' !== $host && str_ends_with( $email, '@' . $host ) );
    }

    /**
     * 網站管理員與 YS CART 商店設定的 Email（小寫）
     *
     * @return list<string>
     */
    public static function site_emails(): array {
        if ( null === self::$site_emails ) {
            self::$site_emails = [ strtolower( (string) get_option( 'admin_email', '' ) ) ];
            $shop              = '\\YangSheep\\Ecommerce\\YSEcommerce';
            if ( class_exists( $shop ) && method_exists( $shop, 'get_instance' ) && method_exists( $shop, 'get_setting' ) ) {
                foreach ( [ 'shop_email', 'ys_ec_store_contact_email', 'admin_email' ] as $key ) {
                    self::$site_emails[] = strtolower( trim( (string) $shop::get_instance()->get_setting( $key, '' ) ) );
                }
            }
        }
        return self::$site_emails;
    }

    /**
     * 含有這個請求裡已知的顧客資料
     */
    private function is_known( string $text ): bool {
        if ( [] === $this->known && [] === $this->digits ) {
            return false;
        }
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        if ( isset( $this->known[ $text ] ) ) {
            return true;
        }
        foreach ( $this->patterns() as $pattern ) {
            if ( 1 === preg_match( $pattern, $text ) ) {
                return true;
            }
        }
        if ( [] !== $this->digits && preg_match_all( '/\+?\d(?:[\s().\-]*\d){7,}/', $text, $found ) ) {
            foreach ( $found[0] as $number ) {
                if ( isset( $this->digits[ self::last_digits( $number ) ] ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 比對樣式：含中文的兩個字以上、其他的三個字元以上，出現在句子裡就算（英數的前後不能接著英數）；備註要四個字以上
     *
     * @return list<string>
     */
    private function patterns(): array {
        if ( null !== $this->patterns ) {
            return $this->patterns;
        }
        $parts = [];
        foreach ( $this->known as $value => $kind ) {
            $value  = (string) $value;
            $length = (int) preg_match_all( '/./su', $value );
            $han    = 1 === preg_match( '/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}]/u', $value );
            if ( $length < max( $kind, $han ? 2 : 3 ) ) {
                continue;
            }
            $quoted  = preg_quote( $value, '/' );
            $parts[] = $han ? $quoted : '(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])';
        }
        $this->patterns = [];
        foreach ( array_chunk( $parts, 200 ) as $chunk ) {
            $this->patterns[] = '/' . implode( '|', $chunk ) . '/iu';
        }
        return $this->patterns;
    }

    private static function last_digits( string $number ): string {
        return substr( (string) preg_replace( '/\D/', '', $number ), -9 );
    }

    /* ───────────── 收集這個請求裡的顧客資料 ───────────── */

    /**
     * @param array<mixed> $strings 這次要查的字
     */
    private function collect( array $strings ): void {
        if ( function_exists( 'wp_get_current_user' ) && ! current_user_can( 'edit_posts' ) ) {
            $this->add_user( wp_get_current_user() );
        }
        foreach ( preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+/i', $this->recipient, $found ) ? $found[0] : [] as $email ) {
            $this->add_known( $email, self::NAME );
            if ( isset( $this->people[ 'email:' . $email ] ) ) {
                continue;
            }
            $this->people[ 'email:' . $email ] = true;
            $user                              = function_exists( 'get_user_by' ) ? get_user_by( 'email', $email ) : false;
            if ( is_object( $user ) ) {
                $this->add_user( $user );
            }
            $this->add_customer( 'email', $email );
        }
        $this->add_orders( $strings );
    }

    /**
     * @param mixed $user WP_User
     */
    private function add_user( $user ): void {
        $id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : 0;
        if ( $id <= 0 || isset( $this->people[ 'user:' . $id ] ) ) {
            return;
        }
        $this->people[ 'user:' . $id ] = true;
        $first                         = trim( (string) ( $user->first_name ?? '' ) );
        $last                          = trim( (string) ( $user->last_name ?? '' ) );
        foreach ( [ $user->display_name ?? '', $user->user_email ?? '', $user->user_login ?? '', $first, $last, $last . $first, trim( $first . ' ' . $last ) ] as $value ) {
            $this->add_known( $value, self::NAME );
        }
        $this->add_customer( 'user_id', $id );
    }

    /**
     * YS CART 顧客資料與收件地址簿
     *
     * @param string     $column user_id 或 email（都有唯一索引）
     * @param int|string $value
     */
    private function add_customer( string $column, $value ): void {
        $placeholder = 'user_id' === $column ? '%d' : '%s';
        foreach ( $this->rows( 'customers', "`{$column}` = {$placeholder} LIMIT 1", [ $value ] ) as $customer ) {
            $this->add_fields( $customer, self::CUSTOMER_FIELDS );
            foreach ( $this->rows( 'addresses', '`customer_id` = %d LIMIT 50', [ (int) ( $customer->id ?? 0 ) ] ) as $address ) {
                $this->add_fields( $address, self::ADDRESS_FIELDS );
            }
        }
    }

    /**
     * 內容裡出現的訂單編號查到的訂單
     *
     * @param array<mixed> $strings
     */
    private function add_orders( array $strings ): void {
        $text = implode( "\n", array_filter( $strings, 'is_string' ) );
        if ( '' !== $this->content ) {
            $text         .= "\n" . wp_strip_all_tags( str_replace( '<', ' <', $this->content ) );
            $this->content = '';
        }
        $tokens = [];
        foreach ( self::order_tokens( $text ) as $token ) {
            if ( ! isset( $this->tokens[ $token ] ) && count( $tokens ) < self::MAX_TOKENS ) {
                $this->tokens[ $token ] = true;
                $tokens[]               = $token;
            }
        }
        if ( [] === $tokens ) {
            return;
        }
        $in = implode( ', ', array_fill( 0, count( $tokens ), '%s' ) );
        foreach ( $this->rows( 'orders', "`order_number` IN ( {$in} ) LIMIT " . self::MAX_ORDERS, $tokens ) as $order ) {
            $this->add_fields( $order, self::ORDER_FIELDS );
            foreach ( preg_split( '/\R/u', (string) ( $order->customer_note ?? '' ) ) ?: [] as $line ) {
                $this->add_known( $line, self::NOTE );
            }
        }
    }

    /**
     * 文字裡像訂單編號的部分：有數字的英數字，含英文字母的三個字元以上、全數字的五碼以上（避開價格與數量）
     *
     * @return list<string>
     */
    public static function order_tokens( string $text ): array {
        preg_match_all( '/(?<![A-Za-z0-9._@\/#-])#?((?=[A-Za-z0-9-]*\d)(?:(?=\d*[A-Za-z-])[A-Za-z0-9][A-Za-z0-9-]{2,49}|\d{5,50}))(?![A-Za-z0-9])/', $text, $found );
        return array_values( array_unique( $found[1] ?? [] ) );
    }

    /**
     * 讀 YS CART 的資料表；沒有 YS CART、讀不到時回空陣列
     *
     * @param array<int, int|string> $values
     * @return array<int, object>
     */
    private function rows( string $table, string $where, array $values ): array {
        global $wpdb;
        if ( ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || ! is_object( $wpdb ) ) {
            return [];
        }
        $name = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . $table;
        // 各版本 YS CART 的欄位不完全相同，所以整列讀出來再取有的欄位
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名由 WordPress 前綴與常數組成，條件是本類別的固定字串。
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$name}` WHERE {$where}", $values ) );
        return is_array( $rows ) ? array_filter( $rows, 'is_object' ) : [];
    }

    /**
     * @param list<string> $fields
     */
    private function add_fields( object $row, array $fields ): void {
        foreach ( $fields as $field ) {
            $this->add_known( $row->$field ?? '', self::NAME );
        }
    }

    /**
     * @param mixed $value
     */
    private function add_known( $value, int $kind ): void {
        $value = is_scalar( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) ) : '';
        if ( '' === $value ) {
            return;
        }
        if ( 1 === preg_match( '/^\+?[\d\s().\-]{8,}$/', $value ) ) {
            $digits = self::last_digits( $value );
            if ( strlen( $digits ) >= 8 ) {
                $this->digits[ $digits ] = true;
            }
            return;
        }
        // 只有標點、一兩碼的數字沒有辨識度
        if ( ! isset( $this->known[ $value ] ) && 1 === preg_match( '/\p{L}|\d{3}/u', $value ) ) {
            $this->known[ $value ] = $kind;
            $this->patterns        = null;
        }
    }

    private function status_machine(): int {
        $query = YSTPAddonsTP::component( 'query' );
        return is_object( $query ) && method_exists( $query, 'get_constant_machine_translated' ) ? (int) $query->get_constant_machine_translated() : self::STATUS_MACHINE;
    }

    private static function is_editor_preview(): bool {
        return 'preview' === ( $_REQUEST['trp-edit-translation'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是不是翻譯編輯器預覽，不寫入請求內容。
    }
}
