<?php
/**
 * 後台總覽頁
 *
 * @var array<string, array<string, mixed>> $modules 全部模組中繼資料
 * @var array<string, bool>                  $status  啟用狀態
 *
 * @package YangSheep\TPAddons
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\TPAddons\Support\YSTPAddonsTP;

$tp_langs   = YSTPAddonsTP::languages();
$tp_default = YSTPAddonsTP::default_language();
$enabled_count = count( array_filter( $status ) );
$impl_count    = count( array_filter( $modules, static fn( $m ) => ! empty( $m['class'] ) ) );
?>
<div class="wrap ystp-wrap">
    <h1 class="ystp-screen-reader">YS TranslatePress Addons</h1>

    <div class="ystp-hero">
        <div class="ystp-hero-main">
            <div class="ystp-hero-title">多語增強</div>
            <div class="ystp-hero-sub">TranslatePress 增強套件 · 由 YANGSHEEP CLOUD 開發與維護</div>
        </div>
        <div class="ystp-hero-side">
            <span class="ystp-version">v<?php echo esc_html( YS_TP_VERSION ); ?></span>
            <span class="ystp-pill ystp-pill-on">
                <span class="ystp-dot"></span>TranslatePress 已連結
            </span>
        </div>
    </div>

    <div class="ystp-stats">
        <div class="ystp-stat">
            <span class="ystp-stat-num"><?php echo esc_html( (string) count( $tp_langs ) ); ?></span>
            <span class="ystp-stat-label">啟用語言</span>
        </div>
        <div class="ystp-stat">
            <span class="ystp-stat-num"><?php echo esc_html( (string) $enabled_count ); ?></span>
            <span class="ystp-stat-label">已啟用模組</span>
        </div>
        <div class="ystp-stat">
            <span class="ystp-stat-num"><?php echo esc_html( $impl_count . ' / ' . count( $modules ) ); ?></span>
            <span class="ystp-stat-label">可用功能</span>
        </div>
        <div class="ystp-stat ystp-stat-langs">
            <span class="ystp-stat-label">目前語言</span>
            <span class="ystp-langchips">
                <?php foreach ( $tp_langs as $code => $name ) : ?>
                    <span class="ystp-chip<?php echo $code === $tp_default ? ' is-default' : ''; ?>">
                        <?php echo esc_html( $name ); ?>
                    </span>
                <?php endforeach; ?>
            </span>
        </div>
    </div>

    <h2 class="ystp-section-title">功能模組</h2>
    <p class="ystp-section-desc">開啟需要的功能；每個模組可獨立啟用或停用。標示「即將推出」者將於後續版本提供。</p>

    <div class="ystp-grid">
        <?php foreach ( $modules as $key => $meta ) :
            $is_impl = ! empty( $meta['class'] );
            $is_on   = ! empty( $status[ $key ] );
            ?>
            <div class="ystp-card<?php echo $is_on ? ' is-on' : ''; ?><?php echo $is_impl ? '' : ' is-soon'; ?>" data-module="<?php echo esc_attr( $key ); ?>">
                <div class="ystp-card-head">
                    <span class="ystp-card-icon dashicons <?php echo esc_attr( $meta['icon'] ); ?>"></span>
                    <label class="ystp-toggle">
                        <input type="checkbox" class="ystp-module-toggle"
                            data-module="<?php echo esc_attr( $key ); ?>"
                            <?php checked( $is_on ); ?>
                            <?php disabled( ! $is_impl ); ?> />
                        <span class="ystp-slider"></span>
                    </label>
                </div>
                <h3 class="ystp-card-title"><?php echo esc_html( $meta['label'] ); ?></h3>
                <p class="ystp-card-desc"><?php echo esc_html( $meta['desc'] ); ?></p>
                <div class="ystp-card-foot">
                    <?php if ( $is_impl ) : ?>
                        <a class="ystp-card-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $meta['page'] ) ); ?>">
                            前往設定 <span class="dashicons dashicons-arrow-right-alt2"></span>
                        </a>
                    <?php else : ?>
                        <span class="ystp-badge-soon">即將推出</span>
                    <?php endif; ?>
                    <span class="ystp-phase">Phase <?php echo esc_html( (string) $meta['phase'] ); ?></span>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php
    $builtin_override = 'override' === \YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo::get( \YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation::SETTING, 'keep' );
    $imported_left    = false;
    foreach ( \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::languages() as $builtin_language ) :
        $builtin = \YangSheep\TPAddons\Support\YSTPAddonsBuiltinImpact::for_language( $builtin_language );
        if ( null === $builtin ) {
            continue;
        }
        $imported_left = $imported_left || $builtin['imported'] > 0;
        ?>
        <div class="ystp-panel" style="margin-top:26px;">
            <div class="ystp-panel-head"><span class="dashicons dashicons-translation"></span>
                <?php
                /* translators: 1: 語言名稱 2: 句數 */
                echo esc_html( sprintf( __( 'YS CART 內建譯文：%1$s（%2$d 句）', 'ys-translatepress-addons' ), $tp_langs[ $builtin_language ] ?? $builtin_language, $builtin['total'] ) );
                ?>
            </div>
            <div class="ystp-panel-body ystp-form" data-form="builtin-<?php echo esc_attr( $builtin_language ); ?>">
                <div class="ystp-options" role="radiogroup" aria-label="<?php esc_attr_e( '站上已經有譯文的句子', 'ys-translatepress-addons' ); ?>">
                    <label class="ystp-option">
                        <input type="radio" name="ystp-builtin-<?php echo esc_attr( $builtin_language ); ?>" value="keep" data-setting="builtin_mode" <?php checked( ! $builtin_override ); ?> />
                        <span class="ystp-option-title"><?php esc_html_e( '保留現有譯文', 'ys-translatepress-addons' ); ?></span>
                        <span class="ystp-option-desc"><?php
                            /* translators: 1: 站上已經有譯文的句數 2: 由內建譯文補上的句數 */
                            echo esc_html( sprintf( __( '站上已經有譯文的 %1$d 句照用，其餘 %2$d 句用內建譯文。', 'ys-translatepress-addons' ), $builtin['store'], $builtin['total'] - $builtin['store'] ) );
                        ?></span>
                    </label>
                    <label class="ystp-option">
                        <input type="radio" name="ystp-builtin-<?php echo esc_attr( $builtin_language ); ?>" value="override" data-setting="builtin_mode" <?php checked( $builtin_override ); ?> />
                        <span class="ystp-option-title"><?php esc_html_e( '用內建譯文覆蓋', 'ys-translatepress-addons' ); ?></span>
                        <span class="ystp-option-desc"><?php
                            /* translators: 1: 會換掉的句數 2: 其中人工核可過的句數 */
                            echo esc_html( sprintf( __( '站上寫法不同的 %1$d 句改用內建譯文，其中 %2$d 句是人工核可過的。站上的譯文不會刪除，改回保留就恢復。', 'ys-translatepress-addons' ), $builtin['different'], $builtin['reviewed'] ) );
                        ?></span>
                    </label>
                </div>
                <button type="button" class="ystp-btn ystp-btn-primary ystp-save-btn" data-form="builtin-<?php echo esc_attr( $builtin_language ); ?>">
                    <span class="dashicons dashicons-saved"></span> <?php esc_html_e( '儲存設定', 'ys-translatepress-addons' ); ?>
                </button>
            </div>
        </div>
    <?php endforeach; ?>

    <?php
    $compat_on   = (int) \YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo::get( 'compat_auto_disable', 1 );
    $hide_upsell = (int) \YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo::get( 'hide_tp_upsell', 0 );
    ?>
    <div class="ystp-panel" style="margin-top:26px;">
        <div class="ystp-panel-head"><span class="dashicons dashicons-shield-alt"></span> 相容性</div>
        <div class="ystp-panel-body ystp-form" data-form="compat">
            <div class="ystp-field">
                <label><?php esc_html_e( '衝突外掛自動停用', 'ys-translatepress-addons' ); ?></label>
                <label class="ystp-toggle" style="margin-top:4px;"><input type="checkbox" data-setting="compat_auto_disable" <?php checked( $compat_on, 1 ); ?> /><span class="ystp-slider"></span></label>
                <p class="ystp-field-desc"><?php esc_html_e( '偵測到與本外掛功能重疊的多語外掛啟用時自動停用，避免同時運作造成衝突。', 'ys-translatepress-addons' ); ?></p>
            </div>
            <div class="ystp-field">
                <label><?php esc_html_e( '隱藏 TranslatePress 升級／推廣提示', 'ys-translatepress-addons' ); ?></label>
                <label class="ystp-toggle" style="margin-top:4px;"><input type="checkbox" data-setting="hide_tp_upsell" <?php checked( $hide_upsell, 1 ); ?> /><span class="ystp-slider"></span></label>
                <p class="ystp-field-desc"><?php esc_html_e( '隱藏 TranslatePress 在後台設定頁與翻譯編輯器顯示的升級／推廣區塊，讓後台更精簡（僅以 CSS 隱藏，不更動 TranslatePress 任何功能）。', 'ys-translatepress-addons' ); ?></p>
            </div>
            <div class="ystp-form-foot">
                <button type="button" class="ystp-btn ystp-btn-primary ystp-save-btn" data-form="compat">
                    <span class="dashicons dashicons-saved"></span> 儲存設定
                </button>
            </div>
        </div>
    </div>

    <?php
    $cleanup_kinds = [
        'personal' => [
            __( '顧客資料', 'ys-translatepress-addons' ),
            __( '已經存進 TranslatePress 的顧客姓名、地址、Email、電話、訂單編號。', 'ys-translatepress-addons' ),
        ],
    ];
    if ( in_array( 'en_US', \YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks::languages(), true ) ) {
        $cleanup_kinds['imported'] = [
            __( '匯入的程式字串英文', 'ys-translatepress-addons' ),
            __( '先前匯入的 YS CART 程式字串英文，自己改過的不列。清除後英文頁改用內建譯文，在英文頁下單寫進訂單備註的字恢復中文。', 'ys-translatepress-addons' ),
        ];
    }
    ?>
    <div class="ystp-panel" id="ys-tp-cleanup" style="margin-top:18px;">
        <div class="ystp-panel-head"><span class="dashicons dashicons-trash"></span> <?php esc_html_e( '清理翻譯資料', 'ys-translatepress-addons' ); ?></div>
        <div class="ystp-panel-body">
            <div class="ystp-options" role="radiogroup" aria-label="<?php esc_attr_e( '要清理的項目', 'ys-translatepress-addons' ); ?>">
                <?php foreach ( $cleanup_kinds as $cleanup_kind => [ $cleanup_title, $cleanup_desc ] ) : ?>
                    <label class="ystp-option">
                        <input type="radio" name="ys-tp-cleanup-kind" value="<?php echo esc_attr( $cleanup_kind ); ?>" <?php checked( $imported_left ? 'imported' : 'personal', $cleanup_kind ); ?> />
                        <span class="ystp-option-title"><?php echo esc_html( $cleanup_title ); ?></span>
                        <span class="ystp-option-desc"><?php echo esc_html( $cleanup_desc ); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="ystp-cleanup-foot">
                <button type="button" class="ystp-btn" id="ys-tp-cleanup-scan">
                    <span class="dashicons dashicons-search"></span> <?php esc_html_e( '檢查', 'ys-translatepress-addons' ); ?>
                </button>
                <button type="button" class="ystp-btn ystp-btn-primary" id="ys-tp-cleanup-remove" hidden></button>
                <span id="ys-tp-cleanup-status" class="ystp-field-desc" role="status"><?php if ( $imported_left ) { esc_html_e( '站上還有以前匯入的英文，請按「檢查」列出，再按「清除」。', 'ys-translatepress-addons' ); } ?></span>
            </div>
            <div id="ys-tp-cleanup-list" hidden>
                <div class="ystp-cleanup-scroll">
                    <table class="ystp-cleanup-table">
                        <thead>
                            <tr>
                                <th scope="col"><input type="checkbox" id="ys-tp-cleanup-all" aria-label="<?php esc_attr_e( '全選', 'ys-translatepress-addons' ); ?>" /></th>
                                <th scope="col"><?php esc_html_e( '原文', 'ys-translatepress-addons' ); ?></th>
                                <th scope="col"><?php esc_html_e( '譯文', 'ys-translatepress-addons' ); ?></th>
                                <th scope="col"><?php esc_html_e( '列入原因', 'ys-translatepress-addons' ); ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="ystp-cleanup-pages" hidden>
                    <button type="button" class="ystp-btn" data-page="-1"><?php esc_html_e( '上一頁', 'ys-translatepress-addons' ); ?></button>
                    <span class="ystp-field-desc"></span>
                    <button type="button" class="ystp-btn" data-page="1"><?php esc_html_e( '下一頁', 'ys-translatepress-addons' ); ?></button>
                </div>
            </div>
        </div>
    </div>

    <div class="ystp-panel" style="margin-top:18px;">
        <div class="ystp-panel-head"><span class="dashicons dashicons-update-alt"></span> 沿用既有翻譯設定</div>
        <div class="ystp-panel-body">
            <p class="ystp-field-desc" style="margin-top:0;">
                <?php esc_html_e( '偵測既有的翻譯網址 slug 與選單語言設定（其他 TranslatePress 多語外掛留下的資料），轉為本外掛欄位並啟用對應模組，讓功能無縫延續。已設定的本外掛欄位不會被覆蓋。', 'ys-translatepress-addons' ); ?>
            </p>
            <div class="ystp-form-foot" style="align-items:center;gap:12px;">
                <button type="button" class="ystp-btn ystp-btn-primary" id="ys-tp-migrate">
                    <span class="dashicons dashicons-update-alt"></span> <?php esc_html_e( '開始沿用', 'ys-translatepress-addons' ); ?>
                </button>
                <span id="ys-tp-migrate-result" class="ystp-field-desc" style="margin:0;"></span>
            </div>
        </div>
    </div>
</div>
