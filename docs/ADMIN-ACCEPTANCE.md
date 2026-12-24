# Magento Admin acceptance

On 24 December 2026, all 26 configurable KramKit products passed a browser test in Magento Open Source 2.4.9 with PHP 8.4.18. The 27 confirmed plans covered 41 distinct settings. Blog required two plans because the first request left two settings untouched. All 27 plans were undone.

## What was verified

The test used a fresh developer-mode installation with Core, Assistant and the 26 products enabled. A test administrator signed in through the regular login page. The Assistant ran under Stores → Configuration, with Magento form keys, scope selection, role checks and request limits enabled. Product selection, chat, preview, confirmation and undo ran through the widget.

1. An ambiguous request brought up a clarification with no actionable change. An explicit follow-up produced the expected before and after values in the current scope.
2. A separate database check confirmed that the preview left all 41 settings unchanged. The plan belonged to the signed-in administrator and the selected product and scope.
3. The administrator chose **Apply all changes**. After a reload the widget showed the new values. The database contained precisely the expected differences.
4. The administrator chose **Undo this plan**. A reload and a database comparison confirmed the original values. The Checkout Insights store view inherited its original value again, with no local override left behind.

All 81 checks across preview, application and undo passed. The audit log ended with 27 rolled-back plans, no pending approvals and no outstanding refreshes.

## Changes checked

The module names below omit the `KramKit_` prefix. Each row represents one confirmation and undo. The values come from synthetic fixtures. Choose settings appropriate to the store.

| Module | Scope | Setting and confirmed change | After undo |
| --- | --- | --- | --- |
| Blog | Default | Show articles on catalog search pages (off → on), Suggest related articles (off → on) | Restored |
| Blog | Default | Show linked products in articles (on → off), Show related reading on product pages (on → off) | Restored |
| Checkout | Default | Show order comment field (on → off), Show checkout coupon field (off → on) | Restored |
| CheckoutAdobePayments | Default | Adobe Payment Services payment guidance (off → on) | Restored |
| CheckoutAdyen | Default | Adyen payment guidance (on → off) | Restored |
| CheckoutBraintree | Default | Braintree payment guidance (off → on) | Restored |
| CheckoutInsights | Store view | Show report methodology (on → off) | Inheritance restored |
| CheckoutMollie | Default | Mollie payment guidance (off → on) | Restored |
| CheckoutMultiSafepay | Default | MultiSafepay payment guidance (on → off) | Restored |
| CheckoutPayNL | Default | PAY. payment guidance (off → on) | Restored |
| CheckoutPayplug | Default | Payplug payment guidance (on → off) | Restored |
| CheckoutPaytrail | Default | Paytrail payment guidance (off → on) | Restored |
| CheckoutQuickPay | Default | QuickPay payment guidance (on → off) | Restored |
| CheckoutStripe | Default | Stripe payment guidance (off → on) | Restored |
| CheckoutWorldline | Default | Worldline payment guidance (on → off) | Restored |
| ElasticSearch | Default | Show category paths (off → on), Show match count (on → off), Enable the search keyboard shortcut (off → on), Show the search button (on → off) | Restored |
| EmailTemplates | Default | Start Email Studio with advanced tools (on → off) | Restored |
| EuVat | Default | Explain how VAT is displayed on product pages (off → on) | Restored |
| FreeGift | Default | Cart reward picker (on → off), Category campaign banners (off → on), Checkout reward picker (on → off), Gift shortcut (off → on), Product page preview (on → off) | Restored |
| GoogleAnalytics | Default | Show GA4 purchase delivery in the order grid (off → on) | Restored |
| LayerNavigation | Default | Show Filter Help (on → off), Show Swatches with Labels (off → on) | Restored |
| LumaCsp | Default | Highlight keyboard focus on supported listings (off → on) | Restored |
| OrderExport | Default | Open the export recipe chooser first (on → off) | Restored |
| PageSpeedOptimizer | Default | Decode offscreen images asynchronously (off → on), Add missing image dimensions (on → off) | Restored |
| PdfStudio | Default | Open the Profiles workspace first (on → off) | Restored |
| SeoSuite | Default | Open Graph for Categories and CMS (off → on), Share previews on X (on → off) | Restored |
| StoreHealth | Default | Show the store health dashboard card (on → off), Detect unusual slowdowns (off → on) | Restored |

## Error handling

| Case | In the widget | Effect |
| --- | --- | --- |
| Checkout explanation without a question | The complete explanation remained visible and Magento added a question. | No plan |
| Adobe Payment Services reply cut short by the output limit | The message suggested asking about one setting at a time. | No plan |
| Store Health timeout | The message asked the administrator to wait a minute before repeating the request. | No plan |

## Scope of the evidence

Magento sent signed requests to an isolated development copy of the KramKit gateway. The provider boundary replayed 54 saved GPT-6 Luna replies from the prior evaluation plus the Checkout explanation. The length limit and timeout were injected at that boundary. The 57 requests incurred no provider charges. The exercise verifies the Admin workflow and handling of known replies. It does not measure the accuracy of a fresh model run.

The store used synthetic data. The Checkout add-ons exposed payment guidance only. No payment, account provisioning or external tracking was tested. The production service and shared test store were unchanged.

After disconnecting the gateway, the separate offline integration suite exercised all 26 installed products. It verified 42 field changes and restorations across 41 distinct settings, including Store Health at two scopes. Nineteen local suggestions had changes to review. The suite also rejected stale plans and repeated confirmations. These checks required a populated test catalog for Free Gift and the default product-only widget setting for the visibility test. A final comparison confirmed the original configuration and an empty test catalog.

See [product coverage](AUTO-CONFIGURATION.md#product-coverage) and [test status](STATUS.md).
