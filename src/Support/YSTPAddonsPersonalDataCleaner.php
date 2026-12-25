<?php
/**
 * 清除已經存進 TranslatePress 字串表的顧客資料
 *
 * YSTPAddonsPersonalData 擋的是之後的；這裡找出以前存進去的，列給店家看過、勾選後才刪。
 *
 * 怎麼判斷：
 * - 姓名、地址：和訂單、顧客、收件地址簿、會員資料裡真的有的比對。只認整段相同，或拆開後其中一段完全相同
 *   （「您好，王小明」拆出「王小明」），不看有沒有包含，兩個字的姓名才不會誤中一般的詞
 * - Email、電話、遮蔽過的姓名與帳號：看寫法；訂單編號：要真的有這張訂單
 * - 不列：商店設定裡的店名、電話、地址、Email，網站人員的名稱，網頁、商品、分類、選單裡本來就有的字，YS CART 介面的字
 *
 * 順序是先讀「誰是顧客」、再讀「哪些是網站公開的字」、最後才看字串表，每段都依主鍵分批讀。前兩段的結果只留雜湊值
 * （不存姓名地址），放在一小時後失效的暫存，做完就刪；所以字串表再大、訂單再多，每一列都只讀一次。
 *
 * 涵蓋所有語言的一般字串表（trp_dictionary_*）與原文總表（trp_original_strings、trp_original_meta）。
 * 刪掉的如果其實是網站自己的字，下次有人開到那一頁，TranslatePress 會重新收錄。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsPersonalDataCleaner extends YSTPAddonsCleaner {

    /** 一次讀幾列：顧客、網頁內容、字串 */
    private const ROWS = [ 'people' => 2000, 'content' => 100, 'strings' => 2000 ];

    /** 超過這個長度（位元組）的文字不找姓名與地址：長文 */
    private const MAX_LENGTH = 600;

    /** 空白分開的詞超過這個數就不逐段組合 */
    private const MAX_WORDS = 12;

    /** 一份暫存最多幾個雜湊值 */
    private const MAX_HASHES = 60000;

    /** 暫存的名稱開頭 */
    private const STATE = 'ys_tp_cleanup_';

    /** 台灣的手機與市話：0912-345-678、+886 912 345 678、(02) 2345-6789 */
    private const PHONE = '/(?<![\d.])(?:\+?886[\s-]?|\(?0)(?:9\d{2}[\s-]?\d{3}[\s-]?\d{3}|[2-8]\d?[\s()-]{0,2}\d{3,4}[\s-]?\d{4})(?![\d.])/';

    /** 拆句子的標點 */
    private const MARKS      = '\n，,、：:；;。！!？?|｜\/／（）()「」『』【】\[\]〈〉《》"“”~～…•';
    private const SEPARATORS = '/[' . self::MARKS . ']+/u';

    /** 稱呼與問候：王小明 先生、親愛的王小明 */
    private const TITLES = '/^(?:親愛的|嗨|哈囉|Hi|Hello|Dear)\s*|\s*(?:先生|小姐|女士|同學|您好|你好)$/iu';

    /** 看起來有門牌或路名的才當地址 */
    private const ADDRESS = '/[路街巷弄號段村里鄰]|\d.*\p{L}|\p{L}.*\d/u';

    /** 不拿來比對的設定：金鑰與密碼 */
    private const SECRET = '/key|secret|token|password|passwd|hash|salt|credential|_iv$/i';

    private const ADDRESS_COLUMNS = [ 'billing_address', 'billing_address2', 'shipping_address', 'shipping_address2' ];

    /** YS CART 有顧客姓名與地址的資料表：姓名欄位、地址欄位（後面接 2 的是前一欄的續行） */
    private const PEOPLE = [
        'orders'    => [ [ 'orderer_name', 'billing_name', 'shipping_name', 'invoice_buyer_name' ], self::ADDRESS_COLUMNS ],
        'customers' => [ [ 'display_name', 'billing_name', 'shipping_name' ], self::ADDRESS_COLUMNS ],
        'addresses' => [ [ 'recipient_name' ], [ 'address', 'address2' ] ],
    ];

    /** 會員資料裡的姓名與地址 */
    private const USER_META = [
        'first_name', 'last_name', 'billing_first_name', 'billing_last_name', 'shipping_first_name', 'shipping_last_name',
        'billing_address_1', 'billing_address_2', 'shipping_address_1', 'shipping_address_2',
    ];

    /** YS CART 公開在前台的字 */
    private const CONTENT = [
        'products'           => [ 'title', 'short_description', 'description' ],
        'product_variants'   => [ 'label', 'attributes' ],
        'product_attributes' => [ 'attribute_name', 'attribute_values' ],
        'product_tabs'       => [ 'tab_title', 'tab_content' ],
        'global_tabs'        => [ 'tab_title', 'tab_content' ],
        'categories'         => [ 'name', 'description' ],
        'brands'             => [ 'name', 'description' ],
    ];

    /** 沒有自己的網址、但內容會出現在前台的文章類型 */
    private const PARTS = [ 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'nav_menu_item', 'ct_content_block', 'elementor_library' ];

    /** 這次檢查的代號 */
    private string $run = '';

    /** 已經存了幾份暫存 */
    private int $parts = 0;

    /** @var array<int, string> 讀過的暫存 */
    private array $loaded = [];

    /** @var array<string|int, true> 還沒存的雜湊值 */
    private array $fresh = [];

    /** YS CART 介面的句子（用原文拆句型，和網站有沒有英文無關） */
    private ?YSTPAddonsBuiltinPack $pack = null;

    public function scan( string $cursor ): array {
        $sources    = $this->sources();
        $keys       = array_keys( $sources );
        $this->pack = YSTPAddonsBuiltinPacks::for_language( 'en_US' );

        [ $index, $after ] = $this->open( $cursor, $keys );
        $items             = [];
        $until             = microtime( true ) + static::SECONDS;
        do {
            $next = $this->step( $sources[ $keys[ $index ] ], $after, $items );
            if ( null === $next ) {
                $index++;
            }
            $after = (int) $next;
            if ( count( $this->fresh ) >= self::MAX_HASHES ) {
                $this->store();
            }
        } while ( $index < count( $keys ) && microtime( true ) < $until );

        if ( $index >= count( $keys ) ) {
            for ( $i = 0; $i < $this->parts; $i++ ) {
                delete_transient( self::STATE . $this->run . '_' . $i );
            }
            return [ 'items' => array_values( $items ), 'cursor' => '', 'percent' => 100 ];
        }
        $this->store();
        $source = $sources[ $keys[ $index ] ];
        $inside = $after > 0 ? $after / max( 1, $this->last_id( $source['table'], $source['id'] ) ) : 0;
        return [
            'items'   => array_values( $items ),
            'cursor'  => implode( ':', [ $this->run, $this->parts, $after, $keys[ $index ] ] ),
            'percent' => (int) min( 99, 100 * ( $index + $inside ) / count( $keys ) ),
        ];
    }

    public function remove( array $texts ): int {
        $done      = [];
        $meta      = $this->tables( 'trp_original_meta' )[0] ?? '';
        $originals = $this->tables( 'trp_original_strings' );
        foreach ( array_merge( $this->tables( 'trp_dictionary_', true ), $originals ) as $table ) {
            $ids = [];
            foreach ( $this->rows_of( $table, $texts, 'id, original' ) as $row ) {
                $ids[]                          = (int) $row->id;
                $done[ (string) $row->original ] = true;
            }
            $this->delete( $table, 'id', $ids );
            if ( '' !== $meta && in_array( $table, $originals, true ) ) {
                $this->delete( $meta, 'original_id', $ids );
            }
        }
        if ( [] !== $done ) {
            $this->refresh_translatepress();
        }
        return count( $done );
    }

    /**
     * @param list<int> $ids
     */
    private function delete( string $table, string $column, array $ids ): void {
        global $wpdb;
        foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
            $in = implode( ', ', array_fill( 0, count( $batch ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名來自 SHOW TABLES 並檢查過字元，欄位名是本類別的固定字串。
            $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE {$column} IN ( {$in} )", $batch ) );
        }
    }

    /* ───────────── 要讀的資料，依序 ───────────── */

    /**
     * @return array<string, array{type: string, table: string, id: string, columns: list<string>, where: string}>
     */
    private function sources(): array {
        global $wpdb;
        $source  = static fn( string $type, string $table = '', string $id = 'id', array $columns = [], string $where = '' ) => compact( 'type', 'table', 'id', 'columns', 'where' );
        $sources = [ 'own' => $source( 'own' ) ];

        $shop   = defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? YS_ECOMMERCE_TABLE_PREFIX : '';
        $tables = '' === $shop ? [] : array_flip( $this->tables( $shop, true ) );
        $add    = function ( string $type, string $name, array $columns ) use ( &$sources, $source, $shop, $tables ): void {
            global $wpdb;
            $table = $wpdb->prefix . $shop . $name;
            if ( ! isset( $tables[ $table ] ) ) {
                return;
            }
            // 各版本 YS CART 的欄位不完全相同
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名來自 SHOW TABLES 並檢查過字元。
            $existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
            $columns  = array_values( array_intersect( $columns, is_array( $existing ) ? $existing : [] ) );
            if ( [] !== $columns ) {
                $sources[ $name ] = $source( $type, $table, 'id', $columns );
            }
        };

        foreach ( self::PEOPLE as $name => [ $names, $addresses ] ) {
            $add( 'people', $name, array_merge( $names, $addresses ) );
        }
        $sources['users']   = $source( 'people', $wpdb->users, 'ID', [ 'display_name' ] );
        $sources['options'] = $source( 'options' );

        $types                   = array_map( 'sanitize_key', array_merge( array_values( get_post_types( [ 'public' => true ] ) ), self::PARTS ) );
        $sources['posts']        = $source( 'content', $wpdb->posts, 'ID', [ 'post_title', 'post_excerpt', 'post_content' ], " AND post_status = 'publish' AND post_type IN ( '" . implode( "', '", $types ) . "' )" );
        $sources['terms']        = $source( 'content', $wpdb->terms, 'term_id', [ 'name' ] );
        $sources['descriptions'] = $source( 'content', $wpdb->term_taxonomy, 'term_taxonomy_id', [ 'description' ] );
        foreach ( self::CONTENT as $name => $columns ) {
            $add( 'content', $name, $columns );
        }

        foreach ( $this->tables( 'trp_dictionary_', true ) as $table ) {
            $sources[ $table ] = $source( 'strings', $table, 'id', [ 'original', 'translated', 'status' ] );
        }
        foreach ( $this->tables( 'trp_original_strings' ) as $table ) {
            $sources[ $table ] = $source( 'strings', $table, 'id', [ 'original' ] );
        }
        return $sources;
    }

    /**
     * 做一批，回傳接下去的編號；這一項做完了回 null
     *
     * @param array{type: string, table: string, id: string, columns: list<string>, where: string} $source
     * @param array<string, array<string, mixed>>                                                  $items 找到的，依原文合併
     */
    private function step( array $source, int $after, array &$items ): ?int {
        global $wpdb;
        if ( 'own' === $source['type'] ) {
            $this->own();
            return null;
        }
        if ( 'options' === $source['type'] ) {
            // 小工具與佈景設定裡的字（頁尾的店家資訊）
            $rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'widget_' ) . '%', $wpdb->esc_like( 'theme_mods_' ) . '%' ) );
            $this->publish( is_array( $rows ) ? $rows : [] );
            return null;
        }

        $limit   = self::ROWS[ $source['type'] ];
        $columns = implode( ', ', array_merge( [ $source['id'] ], $source['columns'] ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名來自 SHOW TABLES 或 WordPress，欄位與條件是本類別組成的固定字串。
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM `{$source['table']}` WHERE {$source['id']} > %d{$source['where']} ORDER BY {$source['id']} ASC LIMIT %d", $after, $limit ), ARRAY_A );
        $rows = is_array( $rows ) ? $rows : [];
        if ( 'people' === $source['type'] ) {
            $this->people( $rows, $source );
        } elseif ( 'content' === $source['type'] ) {
            $this->publish( array_merge( [], ...array_map( static fn( $row ) => array_values( array_slice( $row, 1 ) ), $rows ) ) );
        } else {
            $this->strings( $rows, $source['table'], $items );
        }
        return count( $rows ) < $limit ? null : (int) max( array_column( $rows, $source['id'] ) );
    }

    /* ───────────── 誰是顧客 ───────────── */

    /**
     * 商店自己的店名、電話、地址、Email，網站人員的名稱
     */
    private function own(): void {
        global $wpdb;
        $values = [];
        foreach ( [ 'blogname', 'blogdescription', 'admin_email', 'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_email_from_name', 'woocommerce_email_from_address' ] as $option ) {
            $values[] = (string) get_option( $option, '' );
        }
        foreach ( get_users( [ 'capability' => 'edit_posts', 'fields' => [ 'ID', 'display_name' ] ] ) as $user ) {
            $values[] = (string) $user->display_name;
        }
        if ( defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ) {
            foreach ( $this->tables( YS_ECOMMERCE_TABLE_PREFIX . 'settings' ) as $table ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名來自 SHOW TABLES 並檢查過字元。
                foreach ( (array) $wpdb->get_results( "SELECT setting_key, setting_value FROM `{$table}`", ARRAY_A ) as $row ) {
                    $values = array_merge( $values, self::texts( [ (string) $row['setting_key'] => $row['setting_value'] ] ) );
                }
            }
        }
        foreach ( $values as $value ) {
            $value = self::plain( $value );
            foreach ( array_merge( [ $value ], preg_split( '/\R/u', $value ) ?: [] ) as $line ) {
                $this->note( 'own name', self::name( $line ) );
                foreach ( self::address_forms( $line ) as $form ) {
                    $this->note( 'own address', $form );
                }
            }
            $this->note_contacts( $value );
        }
    }

    /**
     * 訂單、顧客、地址簿、會員資料裡的姓名與地址
     *
     * @param list<array<string, mixed>> $rows
     * @param array{table: string, id: string, columns: list<string>} $source
     */
    private function people( array $rows, array $source ): void {
        global $wpdb;
        if ( $source['table'] === $wpdb->users ) {
            $rows = $this->with_meta( $rows );
        }
        foreach ( $rows as $row ) {
            foreach ( $row as $column => $value ) {
                if ( false === strpos( (string) $column, 'address' ) ) {
                    $this->note( 'name', self::name( (string) $value ) );
                    continue;
                }
                $this->note( 'address', self::address( (string) $value ) );
                $second = (string) ( $row[ $column . '2' ] ?? '' );
                if ( '' !== $second ) {
                    $this->note( 'address', self::address( $value . $second ) );
                }
            }
        }
    }

    /**
     * 會員的姓名（姓、名分開存的組起來）與地址
     *
     * @param list<array<string, mixed>> $users
     * @return list<array<string, string>>
     */
    private function with_meta( array $users ): array {
        global $wpdb;
        $rows = [];
        foreach ( $users as $user ) {
            $rows[ (int) $user['ID'] ] = [ 'display_name' => (string) $user['display_name'] ];
        }
        $meta = [];
        foreach ( array_chunk( array_keys( $rows ), self::BATCH ) as $ids ) {
            $in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
            $as = implode( ', ', array_fill( 0, count( self::USER_META ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 佔位符數量與值相同。
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM `{$wpdb->usermeta}` WHERE user_id IN ( {$in} ) AND meta_key IN ( {$as} )", array_merge( $ids, self::USER_META ) ), ARRAY_A ) as $row ) {
                $meta[ (int) $row['user_id'] ][ $row['meta_key'] ] = trim( (string) $row['meta_value'] );
            }
        }
        foreach ( $meta as $id => $values ) {
            foreach ( [ '', 'billing_', 'shipping_' ] as $kind ) {
                $first = $values[ $kind . 'first_name' ] ?? '';
                $last  = $values[ $kind . 'last_name' ] ?? '';
                $rows[ $id ] += [ $kind . 'joined' => $last . $first, $kind . 'spaced' => $last . ' ' . $first, $kind . 'latin' => $first . ' ' . $last ];
                $rows[ $id ] += [ $kind . 'address' => $values[ $kind . 'address_1' ] ?? '', $kind . 'address2' => $values[ $kind . 'address_2' ] ?? '' ];
            }
        }
        return array_values( $rows );
    }

    /* ───────────── 哪些是網站公開的字 ───────────── */

    /**
     * 網頁、商品、分類裡的字：看起來像顧客資料的記成公開的，字串表裡同一段就不列
     *
     * @param list<mixed> $contents
     */
    private function publish( array $contents ): void {
        $nodes = [];
        foreach ( self::texts( $contents ) as $text ) {
            $text = (string) preg_replace( '~<!--.*?-->|<(script|style)\b.*?</\1\s*>|\[/?[a-z][^\]]*\]~is', "\n", $text );
            // 連結網址裡的（mailto:、tel:）也算
            $this->note_contacts( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
            // TranslatePress 一段字存一筆：標籤之間的字、有換行的再分行、行內標籤不拆開的整段
            foreach ( preg_split( '/<[^>]*>/', $text ) ?: [] as $node ) {
                $nodes[] = $node;
                if ( false !== strpos( trim( $node ), "\n" ) ) {
                    array_push( $nodes, ...explode( "\n", $node ) );
                }
            }
            array_push( $nodes, ...array_map( 'strip_tags', preg_split( '~</?(?:p|div|li|ul|ol|td|th|tr|table|h[1-6]|br|section|figure|figcaption|blockquote)\b[^>]*>~i', $text ) ?: [] ) );
        }
        $nodes = array_values( array_unique( array_filter( array_map( 'trim', $nodes ), 'strlen' ) ) );
        foreach ( $this->classify( $nodes ) as $i => $unused ) {
            $this->note( 'text', self::fold( $nodes[ $i ] ) );
        }
    }

    /* ───────────── 字串表 ───────────── */

    /**
     * @param list<array<string, mixed>>          $rows
     * @param array<string, array<string, mixed>> $items
     */
    private function strings( array $rows, string $table, array &$items ): void {
        global $wpdb;
        $default  = strtolower( YSTPAddonsTP::default_language() );
        $suffix   = (string) preg_replace( '/^' . preg_quote( $wpdb->prefix . 'trp_dictionary_', '/' ) . '(?:' . preg_quote( $default, '/' ) . '_)?/', '', $table );
        $language = self::language_name( $suffix );
        foreach ( $this->classify( array_map( static fn( $row ) => (string) $row['original'], $rows ) ) as $i => $reasons ) {
            $text           = (string) $rows[ $i ]['original'];
            $translated     = (string) ( $rows[ $i ]['translated'] ?? '' );
            $items[ $text ] = $items[ $text ] ?? [ 'text' => $text, 'translations' => [], 'reason' => implode( '、', $reasons ), 'checked' => true ];
            if ( '' === $translated ) {
                continue;
            }
            $items[ $text ]['translations'][] = [ 'language' => $language, 'text' => $translated ];
            if ( $items[ $text ]['checked'] && self::STATUS_HUMAN === (int) $rows[ $i ]['status'] ) {
                // 可能是店家自己翻的句子，由店家決定
                $items[ $text ]['checked'] = false;
                $items[ $text ]['reason'] .= __( '（譯文人工核可過，沒有預先勾選）', 'ys-translatepress-addons' );
            }
        }
    }

    /**
     * 哪幾段是顧客資料、為什麼
     *
     * @param list<string> $texts
     * @return array<int, list<string>> 第幾段 => 原因
     */
    private function classify( array $texts ): array {
        $want   = [];
        $checks = [];
        $orders = [];
        $ask    = static function ( string $kind, string $value ) use ( &$want ): string {
            $hash          = self::hash( $kind, $value );
            $want[ $hash ] = true;
            return $hash;
        };
        foreach ( $texts as $i => $text ) {
            $plain = self::plain( $text );
            if ( '' === $plain || $this->is_interface( $plain ) ) {
                continue;
            }
            $found = [];
            if ( strlen( $plain ) <= self::MAX_LENGTH ) {
                foreach ( $this->names( $plain ) as $name ) {
                    $found[] = [ 'name', $name, $ask( 'name', $name ), $ask( 'own name', $name ) ];
                }
                foreach ( self::addresses( $plain ) as $form => $address ) {
                    $found[] = [ 'address', $address, $ask( 'address', (string) $form ), $ask( 'own address', (string) $form ) ];
                }
            }
            foreach ( self::contacts( $plain ) as [ $kind, $value, $key ] ) {
                $found[] = [ $kind, $value, null, $ask( $kind, $key ) ];
            }
            if ( YSTPAddonsPersonalData::is_masked( $plain ) ) {
                $found[] = [ 'masked', '', null, null ];
            }
            foreach ( YSTPAddonsPersonalData::order_tokens( $plain ) as $token ) {
                $orders[ $token ][] = $i;
            }
            $checks[ $i ] = [ $ask( 'text', self::fold( $text ) ), $found ];
        }

        foreach ( $this->existing_orders( array_map( 'strval', array_keys( $orders ) ) ) as $number ) {
            foreach ( $orders[ $number ] ?? [] as $i ) {
                $checks[ $i ][1][] = [ 'order', $number, null, null ];
            }
        }

        $hit = [];
        if ( [] !== $want ) {
            foreach ( $this->hashes() as $hashes ) {
                foreach ( $hashes as $hash ) {
                    if ( isset( $want[ $hash ] ) ) {
                        $hit[ $hash ] = true;
                    }
                }
            }
        }
        $out = [];
        foreach ( $checks as $i => [ $public, $found ] ) {
            if ( isset( $hit[ $public ] ) ) {
                continue;
            }
            $reasons = [];
            foreach ( $found as [ $kind, $value, $needs, $unless ] ) {
                if ( ( null === $needs || isset( $hit[ $needs ] ) ) && ( null === $unless || ! isset( $hit[ $unless ] ) ) && ! isset( $reasons[ $kind ] ) ) {
                    $reasons[ $kind ] = self::reason( $kind, $value );
                }
            }
            if ( [] !== $reasons ) {
                $out[ $i ] = array_values( $reasons );
            }
        }
        return $out;
    }

    private static function reason( string $kind, string $value ): string {
        switch ( $kind ) {
            case 'name':
                /* translators: %s: 顧客姓名 */
                return sprintf( __( '顧客姓名「%s」', 'ys-translatepress-addons' ), $value );
            case 'address':
                /* translators: %s: 顧客地址 */
                return sprintf( __( '顧客地址「%s」', 'ys-translatepress-addons' ), $value );
            case 'email':
                /* translators: %s: Email */
                return sprintf( __( 'Email「%s」', 'ys-translatepress-addons' ), $value );
            case 'phone':
                /* translators: %s: 電話 */
                return sprintf( __( '電話「%s」', 'ys-translatepress-addons' ), $value );
            case 'order':
                /* translators: %s: 訂單編號 */
                return sprintf( __( '訂單編號「%s」', 'ys-translatepress-addons' ), $value );
            default:
                return __( '遮蔽過的姓名或帳號', 'ys-translatepress-addons' );
        }
    }

    /**
     * YS CART 介面的字：有顧客叫「會員」「測試」時，介面的字不會被列入
     */
    private function is_interface( string $text ): bool {
        return null !== $this->pack && null !== $this->pack->literal( $text );
    }

    /**
     * @param list<string> $tokens
     * @return list<string> 真的有這張訂單的編號
     */
    private function existing_orders( array $tokens ): array {
        global $wpdb;
        if ( [] === $tokens || ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ) {
            return [];
        }
        $table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'orders';
        $out   = [];
        foreach ( array_chunk( $tokens, self::BATCH ) as $batch ) {
            $in = implode( ', ', array_fill( 0, count( $batch ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名由前綴與常數組成，佔位符數量與值相同。
            $found = $wpdb->get_col( $wpdb->prepare( "SELECT order_number FROM `{$table}` WHERE order_number IN ( {$in} )", $batch ) );
            $out   = array_merge( $out, is_array( $found ) ? $found : [] );
        }
        return $out;
    }

    /* ───────────── 拆出姓名、地址、聯絡方式 ───────────── */

    /**
     * 可能是姓名的部分：整段、YS CART 句型代入的值、標點與空白分開的每一段
     *
     * 兩個字的姓名、單獨一個英文字很容易和一般的詞相同（安心、Rose），只認整段、代入的值、冒號後面、去掉稱呼剩下的。
     *
     * @return list<string>
     */
    private function names( string $text ): array {
        $parts = [];
        foreach ( preg_split( self::SEPARATORS, $text ) ?: [] as $piece ) {
            $parts += array_fill_keys( self::runs( $piece ), false );
        }
        preg_match_all( '/(?:^|[：:\n])([^' . self::MARKS . ']+)/u', $text, $lead );
        $whole = array_merge( [ $text ], null === $this->pack ? [] : $this->pack->values( $text ), 1 === preg_match( '/[：:\n]/u', $text ) ? $lead[1] : [] );
        $parts = array_fill_keys( $whole, true ) + $parts;
        $out   = [];
        foreach ( $parts as $part => $sure ) {
            $part  = trim( (string) $part );
            $plain = (string) preg_replace( self::TITLES, '', $part );
            foreach ( [ [ $part, $sure ], [ $plain, $sure || $plain !== $part ] ] as [ $value, $certain ] ) {
                $name = self::name( $value );
                if ( '' !== $name && ( $certain || 1 === preg_match( '/^(?=.*[^\x00-\x7F]).{3}|\S \S/u', $name ) ) && ! $this->is_interface( $name ) ) {
                    $out[ $name ] = $name;
                }
            }
        }
        return array_map( 'strval', array_values( $out ) );
    }

    /**
     * 可能是地址的部分
     *
     * @return array<string, string> 比對用的寫法 => 畫面上的寫法
     */
    private static function addresses( string $text ): array {
        if ( 1 !== preg_match( self::ADDRESS, $text ) ) {
            return [];
        }
        $out = [];
        foreach ( array_unique( array_merge( [ $text ], preg_split( '/[：:\n]/u', $text ) ?: [], preg_split( self::SEPARATORS, $text ) ?: [] ) ) as $piece ) {
            foreach ( self::runs( $piece ) as $run ) {
                foreach ( self::address_forms( $run ) as $form ) {
                    $out[ $form ] = $out[ $form ] ?? $run;
                }
            }
        }
        return $out;
    }

    /**
     * 空白分開的詞，所有連續的組合（「王小明 您好」→ 王小明、您好、王小明 您好）
     *
     * @return list<string>
     */
    private static function runs( string $text ): array {
        $words = preg_split( '/\s+/u', trim( $text ) ) ?: [];
        $count = count( $words );
        if ( $count > self::MAX_WORDS ) {
            return [ implode( ' ', $words ) ];
        }
        $out = [];
        for ( $from = 0; $from < $count; $from++ ) {
            for ( $size = 1; $from + $size <= $count; $size++ ) {
                $out[] = implode( ' ', array_slice( $words, $from, $size ) );
            }
        }
        return $out;
    }

    /**
     * 姓名的比對寫法；不像姓名（一個字、沒有文字、太長、Email）回空字串
     */
    private static function name( string $value ): string {
        $value  = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
        $length = (int) preg_match_all( '/./u', $value );
        $han    = 1 === preg_match( '/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}]/u', $value );
        return $length < ( $han ? 2 : 3 ) || $length > 40 || 1 !== preg_match( '/\p{L}/u', $value ) || false !== strpos( $value, '@' ) ? '' : $value;
    }

    /**
     * 地址的比對寫法：不管空白、全形數字、臺與台；不像地址回空字串
     */
    private static function address( string $value ): string {
        $value = strtolower( strtr( (string) preg_replace( '/[\s,，]+/u', '', $value ), [
            '臺' => '台',
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        ] ) );
        return (int) preg_match_all( '/./u', $value ) < 5 || 1 !== preg_match( self::ADDRESS, $value ) ? '' : $value;
    }

    /**
     * 地址去掉郵遞區號、縣市、鄉鎮市區之後的各種寫法（資料表裡縣市與街道分開存，頁面上接在一起）
     *
     * @return list<string>
     */
    private static function address_forms( string $value ): array {
        $whole = self::address( $value );
        if ( '' === $whole ) {
            return [];
        }
        $rest  = (string) preg_replace( '/^\d{3,6}(?=\D)/', '', $whole );
        $forms = [ $whole, $rest ];
        $chars = preg_split( '//u', $rest, 11, PREG_SPLIT_NO_EMPTY ) ?: [];
        foreach ( $chars as $i => $char ) {
            if ( $i < 10 && in_array( $char, [ '縣', '市', '鄉', '鎮', '區' ], true ) ) {
                $forms[] = implode( '', array_slice( $chars, $i + 1 ) );
            }
        }
        return array_values( array_unique( array_filter( array_map( [ self::class, 'address' ], $forms ), 'strlen' ) ) );
    }

    /**
     * 文字裡的 Email 與電話
     *
     * @return list<array{0: string, 1: string, 2: string}> 種類、畫面上的寫法、比對用的寫法
     */
    private static function contacts( string $text ): array {
        $out = [];
        foreach ( YSTPAddonsPersonalData::emails( $text ) as $email ) {
            $out[] = [ 'email', $email, strtolower( $email ) ];
        }
        foreach ( preg_match_all( self::PHONE, $text, $found ) ? $found[0] : [] as $phone ) {
            $out[] = [ 'phone', $phone, substr( (string) preg_replace( '/\D/', '', $phone ), -8 ) ];
        }
        return $out;
    }

    private function note_contacts( string $text ): void {
        foreach ( self::contacts( $text ) as [ $kind, , $key ] ) {
            $this->note( $kind, $key );
        }
    }

    /**
     * 純文字：標籤換成換行、實體解回
     */
    private static function plain( string $text ): string {
        return trim( html_entity_decode( (string) preg_replace( '/<[^>]*>/', "\n", $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    }

    /**
     * 比較整段是不是同一句：不管標籤、空白，以及 WordPress 顯示時會換寫法的引號、破折號、刪節號
     */
    private static function fold( string $text ): string {
        return (string) preg_replace( '/[\s"\'.\-\x{2013}\x{2014}\x{2018}\x{2019}\x{201C}\x{201D}\x{2026}]+/u', '', self::plain( $text ) );
    }

    /**
     * 陣列、JSON、序列化資料裡的每一段文字；金鑰與密碼的欄位略過
     *
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function texts( array $values, int $depth = 0 ): array {
        $out = [];
        foreach ( $values as $key => $value ) {
            if ( is_string( $key ) && 1 === preg_match( self::SECRET, $key ) ) {
                continue;
            }
            if ( is_string( $value ) && 1 === preg_match( '/^\s*[\[{]/', $value ) ) {
                $value = json_decode( $value, true ) ?? $value;
            } elseif ( is_string( $value ) && 1 === preg_match( '/^a:\d+:\{/', $value ) ) {
                $list  = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- 只讀網站自己的設定，不還原物件；格式不對就當一般文字。
                $value = is_array( $list ) ? $list : $value;
            }
            if ( is_array( $value ) && $depth < 12 ) {
                array_push( $out, ...self::texts( $value, $depth + 1 ) );
            } elseif ( is_string( $value ) && '' !== trim( $value ) ) {
                $out[] = $value;
            }
        }
        return $out;
    }

    /* ───────────── 分批之間的暫存 ───────────── */

    /**
     * 讀出上次做到哪裡；空字串＝開始新的檢查
     *
     * @param list<string> $keys
     * @return array{0: int, 1: int} 第幾項、從哪個編號之後
     */
    private function open( string $cursor, array $keys ): array {
        if ( '' === $cursor ) {
            $this->run = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 12 );
            return [ 0, 0 ];
        }
        $index = 1 === preg_match( '/^([0-9a-f]{12}):(\d{1,5}):(\d+):(\w+)$/D', $cursor, $m ) ? array_search( $m[4], $keys, true ) : false;
        if ( false === $index ) {
            throw new \RuntimeException( esc_html__( '檢查中斷了，請重新檢查。', 'ys-translatepress-addons' ) );
        }
        $this->run   = $m[1];
        $this->parts = (int) $m[2];
        return [ $index, (int) $m[3] ];
    }

    private function note( string $kind, string $value ): void {
        if ( '' !== $value ) {
            $this->fresh[ self::hash( $kind, $value ) ] = true;
        }
    }

    private static function hash( string $kind, string $value ): string {
        return substr( md5( $kind . '|' . $value, true ), 0, 8 );
    }

    private function store(): void {
        if ( [] !== $this->fresh ) {
            set_transient( self::STATE . $this->run . '_' . $this->parts++, base64_encode( implode( '', array_keys( $this->fresh ) ) ), HOUR_IN_SECONDS ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 二進位的雜湊值要能存進文字欄位。
            $this->fresh = [];
        }
    }

    /**
     * 到目前為止記下的雜湊值，一份一份給
     *
     * @return iterable<list<string|int>>
     */
    private function hashes(): iterable {
        for ( $i = 0; $i < $this->parts; $i++ ) {
            if ( ! isset( $this->loaded[ $i ] ) ) {
                $part = get_transient( self::STATE . $this->run . '_' . $i );
                if ( ! is_string( $part ) || '' === $part ) {
                    throw new \RuntimeException( esc_html__( '檢查中斷了，請重新檢查。', 'ys-translatepress-addons' ) );
                }
                $this->loaded[ $i ] = (string) base64_decode( $part, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 還原 store() 存的雜湊值。
            }
            yield str_split( $this->loaded[ $i ], 8 );
        }
        yield array_keys( $this->fresh );
    }
}
