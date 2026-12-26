# YS TranslatePress Addons

TranslatePress 免費版的增強套件 — 由 YANGSHEEP DESIGN 開發與維護。

搭配 [TranslatePress Multilingual](https://wordpress.org/plugins/translatepress-multilingual/) 使用，為多語網站提供解鎖語言數量、AI 翻譯、SEO、語言切換器、語言偵測、選單與內容語言控制、翻譯匯出匯入等強化功能。

## 功能總覽

| 模組 | 說明 |
|------|------|
| 解鎖語言數量 | 移除免費版「僅 1 個次要語言」限制，可新增無限多語言 |
| 語言切換器 | 全新設計的切換短代碼：固定浮動、彈出視窗、下拉選單等樣式 |
| 語言自動偵測 | 依瀏覽器語言／IP 自動建議語言，重新設計的精緻提示介面 |
| 選單語言控制 | 針對每個選單項目設定在哪些語言顯示或隱藏 |
| 內容語言規則 | 頁面／文章／自訂內容可排除或指定語言顯示，並可設定切換語言時的智慧重導 |
| AI 翻譯 | 支援 OpenAI／Gemini／Claude，提供自動、手動逐頁、全站與排程背景翻譯 |
| SEO 增強 | 翻譯網址 slug、hreflang 與多語 sitemap（相容 Yoast／RankMath） |
| 翻譯匯出／匯入 | 全站或單頁匯出翻譯文字，外部編修後再匯入 |

每個模組皆可於後台「多語增強 → 總覽」獨立啟用或停用。

## 搭配 YS CART

- **內建英文**：網站預設語言是中文時，英文頁面上 YS CART 給顧客看的字句直接顯示英文，不用逐句收錄再翻譯。店家填過的譯文優先；要改用內建的，到「多語增強 → 總覽」選「用內建譯文覆蓋」。「YS CART 自選口味」外掛的前台字句也包含在內。
- 內建英文只在顯示時翻譯，寫進訂單、備註與資料庫的字維持中文；網站語言設成英文、頁面沒有切換語言時不會變。
- 商品名、說明、運送與付款方式名稱等店家自己寫的文字，照常在 TranslatePress 翻譯；填好後，英文頁可以用英文商品名搜尋，英文顧客信與結構化資料也會用同一份譯文。
- 顧客的姓名、電話、Email、地址、訂單編號不存進 TranslatePress 的字串表。以前存進去的，到總覽頁「清理翻譯資料」檢查，會列出每一筆的原文、譯文與原因，勾選後清除。
- 以前匯入過 YS CART 程式字串英文的網站，在英文頁下單時寫進訂單備註的字會是英文；到「多語增強 → 總覽」的「清理翻譯資料」選「匯入的程式字串英文」，按「檢查」，列出後按「清除勾選的 N 筆」，就恢復中文，英文頁改用內建譯文。

其他外掛可以用 `ys_tp_builtin_packs` 濾器帶自己的內建譯文：

```php
add_filter( 'ys_tp_builtin_packs', function ( $packs ) {
    $packs['my-addon'] = [
        'active'    => true,
        'languages' => [ 'en' => __DIR__ . '/languages/builtin-en.php' ], // 回傳 [ '中文原文' => 'English', … ]
    ];
    return $packs;
} );
```

## 系統需求

- WordPress 6.0 以上
- PHP 8.0 以上
- TranslatePress Multilingual（免費版）已安裝並啟用
- 已設定為「漂亮的永久連結」（Pretty Permalinks）

## 隱私說明

- AI 翻譯模組需填入第三方（OpenAI／Gemini／Claude）API 金鑰，金鑰加密後儲存於本站資料庫；網站換過 `AUTH_KEY` 時要重新輸入。
- 翻譯時會將「待翻譯的網站文字」傳送至你所選的 AI 供應商，請依各供應商的資料政策評估。
- 本外掛不蒐集、不外傳任何網站資料至 YANGSHEEP 以外的服務。

## 開發者

**YANGSHEEP DESIGN** — https://yangsheep.com.tw
