=== MXP CF7 Shopline Payment ===
Contributors: mxp
Tags: contact form 7, payment, shopline, taiwan, credit card, line pay
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

讓 Contact Form 7 表單具備 SHOPLINE Payments 收款能力。

== Description ==

MXP CF7 Shopline Payment 是台灣唯一的 CF7 在地金流外掛，支援：

* 信用卡（含分期 3/6/9/12/18/24 期）
* Apple Pay
* LINE Pay
* ATM 銀行轉帳
* 街口支付
* 中租 zingla 銀角零卡分期

= 特色 =

* 在 CF7 表單編輯頁直接設定固定金額、顧客自填金額或讀取 CF7 欄位金額
* 顧客自填金額預設必須付款；可逐表單明確開啟「金額留空時一般送出」
* 可設定付款金額上下限、建議金額與一般送出按鈕文字
* 簡易模式：數位商品僅需 Email 即可收款
* 自動偵測表單欄位映射
* 付款成功自動發送 CF7 郵件通知，可選擇加入付款摘要
* 後台訂單管理和交易記錄
* 支援退款操作
* Webhook 即時狀態更新
* 付款失敗可一鍵重試（免重填表單）
* 提供表單設定、訂單儲存資料及管理員郵件 filters，網站客製化不需修改外掛核心

== Installation ==

1. 上傳外掛到 `/wp-content/plugins/` 目錄
2. 在 WordPress 後台啟用外掛
3. 前往「聯絡表單 → Shopline Payment」設定 API 金鑰
4. 在 CF7 表單編輯頁的「付款」Tab 設定金額和付款方式
5. 在表單中插入 `[shopline_payment]` 標籤

== Frequently Asked Questions ==

= 需要 SHOPLINE Payments 帳號嗎？ =

是的，請先到 shoplinepayments.com 註冊並完成特店審核。

= 支援哪些付款方式？ =

信用卡、Apple Pay、LINE Pay、ATM 銀行轉帳、街口支付、中租零卡分期。

= 可以設定分期嗎？ =

可以，在付款 Tab 中勾選需要的分期期數即可。

= 如何在付款成功郵件中使用交易資料？ =

CF7 的管理員郵件和回覆郵件可使用 `[_slp_amount]`、`[_slp_order_number]`、`[_slp_payment_method]`、`[_slp_session_id]`、`[_slp_trade_order_id]`。也可在「付款」Tab 開啟付款摘要。

= 如何做網站專屬客製化而不修改外掛？ =

外掛提供下列 WordPress filters：

* `mxp_slp_form_settings( array $settings, int $form_id )`：調整單一表單的有效付款設定。
* `mxp_slp_stored_posted_data( array $stored_data, array $posted_data, int $form_id )`：在訂單寫入前移除網站專屬暫存或反垃圾欄位。
* `mxp_slp_payment_summary_mail( array $mail, array $settings )`：調整外掛產生的付款摘要。
* `mxp_slp_admin_mail( array $mail, int $order_id, int $form_id, array $settings, array $slp_data )`：在管理員郵件送出前做最終調整。

`mxp_slp_stored_posted_data` 預設已移除 CF7 transport 欄位、外掛控制欄位及常見 CAPTCHA、蜜罐與 PoW 暫存值。Filter callback 必須回傳 array；非 array 回傳值會被忽略。

== Changelog ==

= 1.2.1 =
* 顧客自填金額新增逐表單「允許不付款送出」設定；新表單預設必須付款，既有表單升級時保留原行為
* 付款成功的管理員通知摘要改為逐表單啟用，可設定主旨前綴並完整支援翻譯
* 新增付款設定、付款摘要、管理員郵件與訂單儲存資料 filters，支援不修改外掛核心的網站客製化
* 訂單寫入前移除 CF7 transport、付款控制及常見反垃圾暫存欄位
* 免費聯絡仍沿用原 CF7 通知，不會被標示為付款成功

= 1.2.0 =
* 相容 Contact Form 7 6.2 新後台選單，恢復設定與訂單入口
* 訂單後台限管理員唯讀存取，避免其他角色查看付款個資或刪除訂單
* 新增付款、重試、退款、Webhook 與寄信流程的並行鎖，避免重複交易
* 先建立本機訂單再建立金流 Session，外部請求失敗時保留可追查狀態
* 修正 PENDING 被誤判失敗及前端過早提供重試按鈕的問題
* 新增 REFUND_PENDING 與 PARTIALLY_REFUNDED 狀態，依 Webhook 確認累積退款
* Webhook 暫時找不到訂單時回傳可重試錯誤，不再永久丟失事件
* 沙盒與正式環境金鑰分開顯示及保存
* 訂單編號改由資料庫 post ID 產生，修正並發重號
* 修正訂單搜尋 SQL 範圍並改為分批串流匯出 CSV
* 清理排程改由啟用或版本升級時建立

= 1.1.5 =
* 金額選填模式：未填金額時顯示一般「傳送」按鈕，填入金額後動態切換為「前往付款」
* 金額為 0 或空白時作為一般表單送出（不觸發付款流程）
* 新增 trade.refund.succeeded webhook 處理，退款成功自動更新訂單狀態為 REFUNDED
* 修正狀態機缺少 SUCCEEDED → REFUNDED 轉移路徑的問題

= 1.1.4 =
* 修正正式環境（production）金鑰前綴錯誤導致連線測試失敗
* 新增升級自動遷移機制，舊版使用者無需重新儲存設定
* 修正 CF7 付款面板在正式環境顯示「請先設定 API 金鑰」的誤判
* 修正隱藏金額欄位觸發 HTML5 validation 導致表單無法儲存
* 修正新建 CF7 表單時付款設定未被儲存的問題
* 更新外掛作者資訊

= 1.1.3 =
* 修正信用卡分期期數已儲存但後台 checkbox 未正確回填勾選的問題
* 強化分期期數設定正規化，統一保存為字串並移除重複值

= 1.1.2 =
* 修正信用卡內嵌 SDK 未套用後台分期期數設定的問題
* 修正內嵌 SDK 初始化金額改由表單設定輸出，避免使用 fallback 金額

= 1.1.1 =
* 修正 CF7 後台付款設定頁可能顯示 JavaScript 原始碼的問題

= 1.1.0 =
* 新增固定金額、顧客自填金額與 CF7 欄位金額模式
* 新增付款金額上下限與建議金額快速選項
* 動態金額自動使用導轉式付款，避免 SDK 初始化金額與實際訂單不一致
* 訂單記錄金額來源與欄位名稱，重試付款沿用原訂單金額
* 新增動態金額完整流程驗證腳本

= 1.0.1 =
* 強化付款設定、金額、付款方式與退款資料驗證
* 改善 API 憑證檢查、金鑰加密完整性與 webhook 冪等清理
* 修正 CF7 REST submission 來源頁 fallback 與付款成功寄信冪等狀態
* 新增本機 smoke、webhook、SHOPLINE sandbox session 與完整流程驗證腳本

= 1.0.0 =
* 初始版本
* 支援導轉式付款（全部 6 種付款方式）
* 內嵌式 SDK 支援（信用卡/Apple Pay）
* 訂單管理後台
* Webhook 即時通知
* 退款功能
* CSV 匯出
