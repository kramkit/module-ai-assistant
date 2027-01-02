# Auto-configuration in Magento Admin

## Merchant workflow

Open **Assistant → Settings** from a KramKit Admin page. Choose the Magento scope in Stores → Configuration before opening the panel. Save native form edits first. The product selector lists installed, enabled products whose fields and permissions match that scope. Each selection starts a new conversation context and leaves the original Admin page open.

After Magento loads a new module or upgrade, open Settings for that product. Assistant checks the profile shipped with the installed version against Magento’s configuration fields before offering changes for review.

1. Choose **Suggest settings locally** for a recommendation without a network request or an AI account. A local recommendation can leave every value unchanged. With an authorized AI route, use **Ask** to explain a goal or revise individual settings instead. For example, “Keep checkout compact and let customers use coupons. Explain the trade-offs.”
2. Read the rationale, product, scope, effective values and inheritance. To customize the proposal, use the current-value checkboxes and **Review selection**. Each plan covers one product at one scope.
3. Choose **Apply all changes** once within 15 minutes. The transaction cannot apply an expired plan, a stale snapshot or another user's approval. Reload any open Magento configuration form before saving it again.
4. In **Recent plans**, choose **Undo this plan** to restore original values and inheritance. Intervening edits block undo. A pending cache refresh can be retried without repeating the database change.

The Assistant never turns on a product, payment method, experiment, email campaign, tracking system or external account. Product settings affect the corresponding feature only when its own prerequisites are met. The two infrastructure packages, Core and Assistant, keep credentials, consent and their own controls in the native Admin.

## Product coverage

The local [product catalog](../etc/products.json) maps the exact Magento names to Composer packages. The table uses the suffix after `KramKit_`. **All** means default, website and store view. **Default** means the global configuration. A star indicates a narrower scope for one field.

| Product | Scope | Settings available for review |
| --- | --- | --- |
| AjaxCart | All | Rating and review count, and previous and next navigation in Quick View |
| Blog | All | Editor-linked products, related articles on product pages, posts in catalog search, topic-based recommendations |
| Checkout | All | Coupon and order comment fields |
| CheckoutInsights | Store view | Explanation of the comparison methodology in the report |
| CheckoutAdobePayments | All | Next-step guidance for Adobe Payment Services |
| CheckoutAdyen | All | Next-step guidance for Adyen methods |
| CheckoutBraintree | All | Next-step guidance for Braintree |
| CheckoutMollie | All | Next-step guidance for Mollie methods |
| CheckoutMultiSafepay | All | Next-step guidance for MultiSafepay methods |
| CheckoutPayNL | All | Next-step guidance for PAY. methods |
| CheckoutPayplug | All | Next-step guidance for Payplug methods |
| CheckoutPaytrail | All | Next-step guidance for Paytrail |
| CheckoutQuickPay | All | Next-step guidance for QuickPay methods |
| CheckoutStripe | All | Next-step guidance for Stripe |
| CheckoutWorldline | All | Next-step guidance for Worldline methods |
| CompanyAccounts | Default and website | Save to Company List shortcut on eligible product pages with company purchasing already enabled |
| ConfigurableProductMatrix | All | Variant SKUs, unavailable variant visibility and visual swatches |
| ElasticSearch | All | Match count, category paths, submit button and keyboard shortcut |
| EmailTemplates | Default | Initial editor mode for administrators without a saved personal choice |
| EuVat | All | Product-page explanation of the existing VAT display mode |
| FreeGift | All | Header, product, category, cart and checkout placements |
| GoogleAnalytics | All | Existing GA4 purchase delivery states in the Admin order grid |
| LayerNavigation | All | Swatch labels and filter help |
| LumaCsp | All | Visible keyboard focus on supported Luma listings |
| OrderExport | Default | Open starter recipes for eligible editors while preserving direct links |
| PageSpeedOptimizer | All | Missing image dimensions and asynchronous decoding on eligible images |
| PdfStudio | Default | Open the Profiles workspace first |
| ProductReviews | All | Highlights in the unfiltered product discussion when enough ratings are available |
| RequestQuote | All | Quote action placement on category and search results where quotes are already enabled |
| SeoSuite | All | Open Graph and X preview metadata |
| StoreHealth | All* | Compare scan timings with recent history. The Admin dashboard card is default only. |

Checkout introduced adapter guidance in 0.6.2. The current payment adapter manifests accept Checkout `^0.6.2 || ^1.0.0-rc.1`. Assistant checks for the presentation API at runtime. Each payment adapter offers only its own next-step guidance under the Checkout configuration permission.

## How recommendations are chosen

Each local rule compares the effective current value and writability with a product-owned recommendation. For Blog, Search Studio and Email Studio, the local advisor distinguishes catalogs of 1–100 products from larger catalogs. For an empty catalog or an administrator without catalog access it skips size-dependent rules. Free Gift checks campaign availability and has its own catalog and placement logic. Other fields use explicit product defaults for advice. The panel shows the reasoning for actual changes. AI can use additional context and explicit merchant goals within the same field list.

## Adding a product

Ship an `etc/assistant.json` file inside the product. Magento supplies the module directory. The Assistant reads a maximum of 32 KiB from that directory, accepts up to 32 fields, and checks the installed Admin configuration tree. Use unique aliases, ordinary Magento Yes/No fields, declared scope flags and the owning section's ACL. Include only presentation or workflow options that can be restored by ordinary config writes. Use `block_html` or `full_page` only when those caches contain affected content.

```json
{
    "acl": "KramKit_Example::config",
    "cache_types": ["block_html", "full_page"],
    "fields": {
        "show_path": {
            "path": "kramkit_example/display/show_path",
            "title": "Show category paths",
            "scopes": ["default", "websites", "stores"],
            "value": true,
            "small_value": false,
            "reason": "Show full paths to distinguish similar categories. Short labels save space in small catalogs."
        }
    }
}
```

The optional `small_value` and `large_value` keys override `value` for the corresponding catalog band. Use true JSON booleans. Add the English title and explanation to the module's translation resources where applicable. Plain configuration fields need no changes in Assistant. For dependencies and custom decisions, use a [registered PHP provider and advisor](ACTIONS.md) as Free Gift does. A registered provider takes precedence.

The two Checkout remaps and seven product-specific boolean validators are individually checked against installed XML. A descriptor cannot select a new destination or backend class. The installed native validator must preserve canonical values on preview, apply and undo. A change to the profile invalidates plans created from its previous definition. Test all scopes, deployment locks, rejection of foreign aliases and an inherited-value round trip on disposable data before distributing a release.

## KramKit.com

Match guidance to a verified Composer package, Magento module name and installed version. A manually copied module may have an unknown version. Avoid version-specific claims without release evidence. The bundled catalog's `guidance_only` marker documents which products offer guidance. Local Magento profiles and permissions determine the available actions. Keep descriptors inside their product releases and run the product matrix when adding or changing a descriptor.

For local verification, dependencies and service limits see [implementation evidence](STATUS.md).
