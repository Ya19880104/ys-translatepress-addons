/**
 * YS TranslatePress Addons — 後台互動
 */
( function ( $ ) {
    'use strict';

    var cfg = window.ysTPAdmin || {};

    function toast( message, isError ) {
        $( '.ystp-toast' ).remove();
        var icon = isError ? 'dashicons-warning' : 'dashicons-yes-alt';
        var $t = $( '<div class="ystp-toast"><span class="dashicons ' + icon + '"></span><span></span></div>' );
        $t.toggleClass( 'is-error', !! isError );
        $t.find( 'span' ).last().text( message );
        $( 'body' ).append( $t );
        // 強制 reflow 後加上 show
        $t.offset();
        $t.addClass( 'show' );
        setTimeout( function () {
            $t.removeClass( 'show' );
            setTimeout( function () { $t.remove(); }, 300 );
        }, 2600 );
    }

    /* 模組啟用／停用 */
    $( document ).on( 'change', '.ystp-module-toggle', function () {
        var $cb     = $( this );
        var module  = $cb.data( 'module' );
        var enabled = $cb.is( ':checked' ) ? 1 : 0;
        $cb.prop( 'disabled', true );

        $.post( cfg.ajax_url, {
            action:  'ys_tp_toggle_module',
            nonce:   cfg.nonce,
            module:  module,
            enabled: enabled
        } ).done( function ( res ) {
            if ( res && res.success ) {
                $cb.closest( '.ystp-card' ).toggleClass( 'is-on', !! enabled );
                toast( res.data.message );
                // 選單顯示與否跟隨模組啟用狀態 → 重新整理讓側邊選單即時反映
                setTimeout( function () { window.location.reload(); }, 550 );
            } else {
                $cb.prop( 'checked', ! enabled );
                toast( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
                $cb.prop( 'disabled', false );
            }
        } ).fail( function () {
            $cb.prop( 'checked', ! enabled );
            toast( cfg.i18n.error, true );
            $cb.prop( 'disabled', false );
        } );
    } );

    /* 儲存設定 */
    $( document ).on( 'click', '.ystp-save-btn', function () {
        var $btn = $( this );
        var form = $btn.data( 'form' );
        var $scope = form ? $( '.ystp-form[data-form="' + form + '"]' ) : $btn.closest( '.ystp-panel' );

        var settings = {};
        $scope.find( '[data-setting]' ).each( function () {
            var $f = $( this );
            var key = $f.data( 'setting' );
            var val;
            if ( $f.is( ':radio' ) && ! $f.is( ':checked' ) ) {
                return;
            }
            if ( $f.is( ':checkbox' ) ) {
                val = $f.is( ':checked' ) ? 1 : 0;
            } else {
                val = $f.val();
            }
            settings[ key ] = val;
        } );

        $btn.prop( 'disabled', true );
        var oldHtml = $btn.html();
        $btn.html( '<span class="dashicons dashicons-update"></span> ' + cfg.i18n.saving );

        $.post( cfg.ajax_url, {
            action:   'ys_tp_save_settings',
            nonce:    cfg.nonce,
            settings: settings
        } ).done( function ( res ) {
            if ( res && res.success ) {
                toast( res.data.message || cfg.i18n.saved );
                // 重新輸入的金鑰存好了，欄位下的紅字拿掉
                $scope.find( '[data-setting]' ).filter( function () { return '' !== $( this ).val(); } ).next( '.ystp-field-error' ).remove();
            } else {
                toast( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
            }
        } ).fail( function () {
            toast( cfg.i18n.error, true );
        } ).always( function () {
            $btn.prop( 'disabled', false ).html( oldHtml );
        } );
    } );

    /* ───────────── 語言自動偵測頁 ───────────── */

    // 自訂提示文字：開關切換 → 顯示／隱藏各語言欄位區塊
    $( document ).on( 'change', '.ystp-detect-custom-toggle', function () {
        $( '.ystp-detect-manual' ).toggle( $( this ).is( ':checked' ) );
    } );

    // 一鍵 AI 翻譯：讀來源語言文字 → 翻譯到其他語言 → 填入欄位（待使用者確認後儲存）
    $( document ).on( 'click', '.ystp-detect-ai-translate', function () {
        var $btn = $( this );
        var src  = String( $btn.data( 'source' ) || '' );
        var slug = src.toLowerCase();
        var title  = $.trim( $( '[data-setting="detect_msg_title_' + slug + '"]' ).val() || '' );
        var accept = $.trim( $( '[data-setting="detect_msg_accept_' + slug + '"]' ).val() || '' );

        if ( ! title && ! accept ) {
            toast( '請先填寫「主要來源語言」的提示文字', true );
            return;
        }

        var targets = [];
        $( '.ystp-detect-lang' ).each( function () {
            var code = String( $( this ).data( 'code' ) || '' );
            if ( code && code !== src ) { targets.push( code ); }
        } );
        if ( ! targets.length ) { toast( '沒有其他語言可翻譯', true ); return; }

        $btn.prop( 'disabled', true );
        var oldHtml = $btn.html();
        $btn.html( '<span class="dashicons dashicons-update"></span> ' + cfg.i18n.saving );

        $.post( cfg.ajax_url, {
            action:  'ys_tp_ai_translate_strings',
            nonce:   cfg.nonce,
            source:  src,
            title:   title,
            accept:  accept,
            targets: targets
        } ).done( function ( res ) {
            if ( res && res.success && res.data && res.data.translations ) {
                $.each( res.data.translations, function ( code, v ) {
                    var s = String( code ).toLowerCase();
                    if ( v && typeof v.title !== 'undefined' ) {
                        $( '[data-setting="detect_msg_title_' + s + '"]' ).val( v.title );
                    }
                    if ( v && typeof v.accept !== 'undefined' ) {
                        $( '[data-setting="detect_msg_accept_' + s + '"]' ).val( v.accept );
                    }
                } );
                toast( res.data.message || cfg.i18n.saved );
            } else {
                toast( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
            }
        } ).fail( function () {
            toast( cfg.i18n.error, true );
        } ).always( function () {
            $btn.prop( 'disabled', false ).html( oldHtml );
        } );
    } );

    /* ───────────── AI 翻譯頁 ───────────── */

    // 供應商區塊切換
    $( document ).on( 'change', '#ys-tp-ai-provider', function () {
        var v = $( this ).val();
        $( '.ystp-ai-provider-block' ).each( function () {
            $( this ).toggle( $( this ).data( 'provider' ) === v );
        } );
    } );

    // 模型下拉 ←→ 自行輸入連動
    $( document ).on( 'change', '.ystp-ai-model-select', function () {
        var $sel = $( this );
        var $custom = $sel.siblings( '.ystp-ai-model-custom' );
        if ( $sel.val() === '__custom__' ) {
            $custom.show().trigger( 'focus' );
        } else {
            $custom.val( $sel.val() ).hide();
        }
    } );

    // 測試連線
    $( document ).on( 'click', '#ys-tp-ai-test', function () {
        var $r = $( '#ys-tp-ai-test-result' ).text( cfg.i18n.saving ).css( 'color', '#7a8a96' );
        $.post( cfg.ajax_url, { action: 'ys_tp_ai_test', nonce: cfg.nonce } )
            .done( function ( res ) {
                if ( res && res.success ) {
                    $r.text( '✓ ' + res.data.message ).css( 'color', '#5b9a8b' );
                } else {
                    $r.text( '✕ ' + ( ( res && res.data && res.data.message ) || cfg.i18n.error ) ).css( 'color', '#b3413a' );
                }
            } ).fail( function () { $r.text( cfg.i18n.error ).css( 'color', '#b3413a' ); } );
    } );

    // 全站翻譯迴圈
    var aiRunning = false;

    function aiUpdate( stats, pending ) {
        $( '#ys-tp-ai-pending' ).text( pending );
        if ( stats ) {
            $.each( stats, function ( code, s ) {
                var $li = $( '#ys-tp-ai-stats li[data-lang="' + code + '"]' );
                $li.find( '.ys-done' ).text( s.done );
                $li.find( '.ys-total' ).text( s.total );
            } );
        }
    }

    function aiStop( msg ) {
        aiRunning = false;
        $( '#ys-tp-ai-run' ).show();
        $( '#ys-tp-ai-stop' ).hide();
        if ( msg ) { $( '#ys-tp-ai-run-status' ).text( msg ); }
    }

    function aiStep( initialPending ) {
        if ( ! aiRunning ) { return; }
        $.post( cfg.ajax_url, { action: 'ys_tp_ai_run_step', nonce: cfg.nonce } )
            .done( function ( res ) {
                if ( res && res.success ) {
                    aiUpdate( res.data.stats, res.data.pending );
                    var done = initialPending - res.data.pending;
                    var pct = initialPending > 0 ? Math.round( done / initialPending * 100 ) : 100;
                    $( '#ys-tp-ai-bar' ).css( 'width', Math.min( 100, Math.max( 0, pct ) ) + '%' );
                    $( '#ys-tp-ai-run-status' ).text( '翻譯中… 剩餘 ' + res.data.pending );
                    if ( res.data.pending > 0 && res.data.translated > 0 ) {
                        aiStep( initialPending );
                    } else {
                        $( '#ys-tp-ai-bar' ).css( 'width', '100%' );
                        aiStop( '完成，剩餘 ' + res.data.pending );
                    }
                } else {
                    aiStop( ( res && res.data && res.data.message ) || cfg.i18n.error );
                }
            } ).fail( function () { aiStop( cfg.i18n.error ); } );
    }

    $( document ).on( 'click', '#ys-tp-ai-run', function () {
        var pending = parseInt( $( '#ys-tp-ai-pending' ).text(), 10 ) || 0;
        if ( pending <= 0 ) { $( '#ys-tp-ai-run-status' ).text( '目前沒有待翻譯字串' ); return; }
        aiRunning = true;
        $( '#ys-tp-ai-run' ).hide();
        $( '#ys-tp-ai-stop' ).show();
        aiStep( pending );
    } );

    $( document ).on( 'click', '#ys-tp-ai-stop', function () { aiStop( '已停止' ); } );

    /* ───────────── 匯出／匯入 ───────────── */

    $( document ).on( 'click', '#ys-tp-io-export', function () {
        var base = $( this ).data( 'base' );
        var only = $( '#ys-tp-io-only' ).is( ':checked' ) ? '&only_translated=1' : '';
        window.location.href = base + only;
    } );

    function sendImport( file, dryRun ) {
        var fd = new FormData();
        fd.append( 'action', 'ys_tp_io_import' );
        fd.append( 'nonce', cfg.nonce );
        fd.append( 'file', file );
        fd.append( 'mode', $( 'input[name="ys-tp-io-mode"]:checked' ).val() || 'keep' );
        if ( dryRun ) { fd.append( 'dry_run', '1' ); }

        var $btn = $( '#ys-tp-io-import' );
        var $r = $( '#ys-tp-io-result' );
        $btn.prop( 'disabled', true );
        $r.text( dryRun ? '計算中…' : cfg.i18n.saving ).css( 'color', '#7a8a96' );

        return fetch( cfg.ajax_url, { method: 'POST', body: fd, credentials: 'same-origin' } )
            .then( function ( res ) { return res.json(); } )
            .then( function ( res ) {
                if ( ! res || ! res.success ) {
                    $r.text( '✕ ' + ( ( res && res.data && res.data.message ) || cfg.i18n.error ) ).css( 'color', '#b3413a' );
                    return;
                }
                if ( dryRun ) {
                    $( '#ys-tp-io-keep' ).text( res.data.keep_text );
                    $( '#ys-tp-io-override' ).text( res.data.override_text );
                    $r.text( res.data.other_text ).css( 'color', '#7a8a96' );
                    return;
                }
                $r.text( '✓ ' + res.data.message ).css( 'color', '#5b9a8b' );
            } )
            .catch( function () { $r.text( cfg.i18n.error ).css( 'color', '#b3413a' ); } )
            .finally( function () { $btn.prop( 'disabled', false ); } );
    }

    // 選好檔案先算出兩個選項各影響幾句
    $( document ).on( 'change', '#ys-tp-io-file', function () {
        if ( this.files && this.files[0] ) { sendImport( this.files[0], true ); }
    } );

    $( document ).on( 'click', '#ys-tp-io-import', function () {
        var file = ( document.getElementById( 'ys-tp-io-file' ).files || [] )[0];
        if ( ! file ) { $( '#ys-tp-io-result' ).text( '請先選擇 JSON 檔' ).css( 'color', '#b3413a' ); return; }
        sendImport( file, false );
    } );

    /* ───────────── 沿用既有翻譯設定 ───────────── */
    $( document ).on( 'click', '#ys-tp-migrate', function () {
        var $btn = $( this );
        var $r   = $( '#ys-tp-migrate-result' );
        $btn.prop( 'disabled', true );
        var oldHtml = $btn.html();
        $btn.html( '<span class="dashicons dashicons-update"></span> ' + cfg.i18n.saving );
        $r.text( '' ).css( 'color', '#7a8a96' );

        $.post( cfg.ajax_url, { action: 'ys_tp_migrate', nonce: cfg.nonce } )
            .done( function ( res ) {
                if ( res && res.success ) {
                    $r.text( '✓ ' + res.data.message ).css( 'color', '#5b9a8b' );
                    toast( res.data.message );
                } else {
                    $r.text( '✕ ' + ( ( res && res.data && res.data.message ) || cfg.i18n.error ) ).css( 'color', '#b3413a' );
                }
            } )
            .fail( function () { $r.text( cfg.i18n.error ).css( 'color', '#b3413a' ); } )
            .always( function () { $btn.prop( 'disabled', false ).html( oldHtml ); } );
    } );

    /* ───────────── 清理翻譯資料：檢查列出每一筆，清除勾選的 ───────────── */
    var cleanup = { items: [], page: 0, busy: false };
    var CLEANUP_PAGE  = 100; // 一頁幾筆
    var CLEANUP_BATCH = 200; // 一次送幾筆

    function cleanupStatus( text, isError ) {
        $( '#ys-tp-cleanup-status' ).text( text ).css( 'color', isError ? '#b3413a' : '' );
    }

    function cleanupChosen() {
        return cleanup.items.filter( function ( item ) { return item.checked; } );
    }

    // 檢查、清除的過程中不能改勾選、不能換頁
    function cleanupButtons() {
        var chosen = cleanupChosen().length;
        var last   = Math.ceil( cleanup.items.length / CLEANUP_PAGE ) - 1;
        $( '#ys-tp-cleanup' ).find( 'input, button' ).prop( 'disabled', cleanup.busy );
        $( '#ys-tp-cleanup-remove' ).text( '清除勾選的 ' + chosen + ' 筆' )
            .prop( { hidden: ! cleanup.items.length, disabled: cleanup.busy || ! chosen } );
        $( '#ys-tp-cleanup-all' ).prop( { checked: chosen === cleanup.items.length, indeterminate: chosen > 0 && chosen < cleanup.items.length } );
        $( '.ystp-cleanup-pages [data-page="-1"]' ).prop( 'disabled', cleanup.busy || cleanup.page < 1 );
        $( '.ystp-cleanup-pages [data-page="1"]' ).prop( 'disabled', cleanup.busy || cleanup.page >= last );
    }

    function cleanupRender() {
        var pages = Math.max( 1, Math.ceil( cleanup.items.length / CLEANUP_PAGE ) );
        cleanup.page = Math.min( Math.max( 0, cleanup.page ), pages - 1 );
        var from  = cleanup.page * CLEANUP_PAGE;
        var $body = $( '#ys-tp-cleanup-list tbody' ).empty();
        cleanup.items.slice( from, from + CLEANUP_PAGE ).forEach( function ( item, i ) {
            var $box = $( '<input type="checkbox">' ).attr( 'aria-label', '清除「' + item.text + '」' ).data( 'index', from + i ).prop( 'checked', item.checked );
            var $translations = $( '<td>' );
            item.translations.forEach( function ( translation ) {
                $translations.append( $( '<div>' ).append( $( '<span class="ystp-cleanup-lang">' ).text( translation.language ), document.createTextNode( translation.text ) ) );
            } );
            if ( ! item.translations.length ) { $translations.addClass( 'is-none' ).text( '（沒有譯文）' ); }
            $body.append( $( '<tr>' ).append( $( '<td>' ).append( $box ), $( '<td>' ).text( item.text ), $translations, $( '<td>' ).text( item.reason ) ) );
        } );
        $( '#ys-tp-cleanup-list' ).prop( 'hidden', ! cleanup.items.length );
        $( '.ystp-cleanup-pages' ).prop( 'hidden', pages < 2 ).find( 'span' ).text( ( cleanup.page + 1 ) + ' / ' + pages );
        cleanupButtons();
    }

    function cleanupPost( data ) {
        return $.post( cfg.ajax_url, $.extend( { action: 'ys_tp_cleanup', nonce: cfg.nonce, kind: $( 'input[name="ys-tp-cleanup-kind"]:checked' ).val() }, data ) )
            .then( function ( res ) {
                return res && res.success ? res.data : $.Deferred().reject( ( res && res.data && res.data.message ) || cfg.i18n.error );
            }, function () { return $.Deferred().reject( cfg.i18n.error ); } );
    }

    function cleanupDone( text, isError ) {
        cleanup.busy = false;
        cleanupStatus( text, isError );
        cleanupRender();
    }

    function cleanupReset() {
        cleanup.items = [];
        cleanup.page  = 0;
        cleanupStatus( '' );
        cleanupRender();
    }

    // 一段一段檢查到底；同一段原文在好幾種語言都有時合成一筆
    function cleanupScan() {
        var seen = {};
        cleanupReset();
        cleanup.busy = true;
        cleanupButtons();
        cleanupStatus( '檢查中…' );
        ( function next( cursor ) {
            cleanupPost( { cursor: cursor } ).then( function ( data ) {
                data.items.forEach( function ( item ) {
                    var key = 'k' + item.text;
                    if ( ! seen[ key ] ) {
                        seen[ key ] = item;
                        cleanup.items.push( item );
                        return;
                    }
                    seen[ key ].translations = seen[ key ].translations.concat( item.translations );
                    if ( ! item.checked && seen[ key ].checked ) {
                        seen[ key ].checked = false;
                        seen[ key ].reason  = item.reason;
                    }
                } );
                if ( data.cursor ) {
                    cleanupStatus( '檢查中… ' + data.percent + '%，找到 ' + cleanup.items.length + ' 筆' );
                    next( data.cursor );
                    return;
                }
                cleanupDone( cleanup.items.length ? '找到 ' + cleanup.items.length + ' 筆' : '沒有需要清理的資料' );
            }, function ( message ) {
                cleanup.items = [];
                cleanupDone( message, true );
            } );
        } )( '' );
    }

    function cleanupRemove() {
        var texts = cleanupChosen().map( function ( item ) { return item.text; } );
        var total = 0;
        cleanup.busy = true;
        cleanupRender();
        ( function next( from ) {
            if ( from >= texts.length ) {
                cleanupDone( '已清除 ' + total + ' 筆' );
                return;
            }
            var batch = texts.slice( from, from + CLEANUP_BATCH );
            cleanupStatus( '清除中… ' + from + ' / ' + texts.length );
            cleanupPost( { texts: JSON.stringify( batch ) } ).then( function ( data ) {
                total += data.removed;
                cleanup.items = cleanup.items.filter( function ( item ) { return batch.indexOf( item.text ) < 0; } );
                next( from + CLEANUP_BATCH );
            }, function ( message ) { cleanupDone( message, true ); } );
        } )( 0 );
    }

    $( document ).on( 'click', '#ys-tp-cleanup-scan', cleanupScan );
    $( document ).on( 'click', '#ys-tp-cleanup-remove', function () {
        if ( window.confirm( '清除勾選的 ' + cleanupChosen().length + ' 筆？清除後不能復原。' ) ) { cleanupRemove(); }
    } );
    $( document ).on( 'change', 'input[name="ys-tp-cleanup-kind"]', cleanupReset );
    $( document ).on( 'change', '#ys-tp-cleanup-all', function () {
        var on = this.checked;
        cleanup.items.forEach( function ( item ) { item.checked = on; } );
        cleanupRender();
    } );
    $( document ).on( 'change', '#ys-tp-cleanup-list tbody input', function () {
        cleanup.items[ $( this ).data( 'index' ) ].checked = this.checked;
        cleanupButtons();
    } );
    $( document ).on( 'click', '.ystp-cleanup-pages button', function () {
        cleanup.page += Number( $( this ).data( 'page' ) );
        cleanupRender();
    } );

    /* ───────────── 短代碼點擊複製 ───────────── */
    $( document ).on( 'click', '.ystp-sc-code[data-copy]', function () {
        var $c = $( this );
        var text = $c.attr( 'data-copy' );
        function done() {
            $c.addClass( 'copied' );
            setTimeout( function () { $c.removeClass( 'copied' ); }, 1200 );
            toast( '已複製短代碼' );
        }
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            navigator.clipboard.writeText( text ).then( done, function () {} );
        } else {
            var ta = document.createElement( 'textarea' );
            ta.value = text;
            document.body.appendChild( ta );
            ta.select();
            try { document.execCommand( 'copy' ); done(); } catch ( e ) {}
            document.body.removeChild( ta );
        }
    } );

} )( jQuery );
