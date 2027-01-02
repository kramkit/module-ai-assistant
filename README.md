# KramKit AI Assistant for Magento Admin

> [Guide](https://kramkit.com/extensions/#KramKit_AiAssistant) · [Installation](#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/)

## 0.1.3 · Stable release

Find setup steps by product, module or package name. Questions in another language retain the matching change notes after a catalog refresh. Review optional Magento diagnostics and reproduction steps before sending a support request. Update Core and AI Assistant together.

Upgrade AI Assistant to 0.1.3 for offline access to the seven stable release guides. Core stays at 0.1.2. Install both packages from the Magento project root.

```sh
composer require kramkit/module-core:0.1.2 kramkit/module-ai-assistant:0.1.3 --with-dependencies
```

Test on a staging copy before production use. Run the normal Magento upgrade, rebuild generated classes and static assets, and clear the affected caches.

This free module adds a compact assistant to KramKit Admin pages and pages with KramKit blocks. It can also run independently. The bundled catalog covers 76 modules and add-ons. With the matching product profiles installed, the Assistant supports [49 reversible settings across 31 of them](docs/AUTO-CONFIGURATION.md). The remaining 45 have guidance only. It makes no storefront network requests.

Version [0.1.3](CHANGELOG.md) leaves AI questions and notifications off by default. The inventory connection does not grant chat or support access. Enable online features only for authorized installations. Existing operator settings are preserved.

## Release verification

Release checks used a fresh Magento Open Source 2.4.8-p5 installation with Adobe patches, `magento/magento-jwt-framework` 2.0.3, PHP 8.4, MySQL 8.4, OpenSearch 3.10.1 and Composer 2.11.4. The checks used Magento Admin and Luma on an isolated store with seven KramKit modules. The checks covered the store connection, the Admin experience and scoped configuration changes across five product integrations. Each applied change was read back from Magento and reverted.

Composer blocked dependency resolution on a clean Magento Open Source 2.4.9 installation under its security policy for `predis/predis`. Composer security enforcement stayed enabled.

## Try the local workflow

1. Install the packages on a development store and grant the Assistant permissions under System → Permissions → User Roles. Sign out and back in after changing a role.
2. Open Stores → Configuration and choose a KramKit section. Select the desired scope and save any pending native form edits before opening Assistant.
3. Open Settings, choose the product, then select Suggest settings locally. Read the trade-offs and check every proposed change. Alternatively, change specific checkboxes and select Review selection. A preview is valid for 15 minutes.
4. Select Apply all changes once. Review the actual result, then reload the native form. Use Settings → Recent plans → Undo this plan to restore the previous values and inheritance. A subsequent edit can invalidate a plan.
5. Try Ask → Search locally without a connection. Use a product name, Magento module name or Composer package. Asking about another product selects its documentation. Try “What changed in Blog?” to check the installed release. Setup, verification and change notes require an exact version match. To change settings, explicitly select that product under Settings. For AI guidance, use [shared AI](docs/PROVIDERS.md#shared-gateway) on an authorized installation after service activation, or choose a [personal provider](docs/PROVIDERS.md). For Free Gift, ask “Optimize these placements for my store. Explain the checkout trade-offs.” If the assistant asks which placements you mean, reply in the same thread. The assistant reads the current settings again before showing a proposal. Check the product, scope, Before and After values, and inheritance. Only **Apply all changes** saves the reviewed plan.

## Shared AI without a provider key

The default route uses KramKit Core and an authorized workspace. The deployment operator supplies an environment signing key. After the store is verified, compare the fingerprint in **System → Tools → KramKit Connection** with **My workspace → Shared AI for Magento** in the KramKit account. Request the code there and confirm chat in Magento within five minutes. The owner can revoke access in the workspace. Local tools remain available without a connection. Shared chat requires an approved installation in the limited pilot. Support access is granted separately.

## Installation

Install the [Assistant package](https://packagist.org/packages/kramkit/module-ai-assistant) with Composer. Products that require KramKit Core install the Assistant as a dependency. For a standalone Assistant, require only `kramkit/module-ai-assistant:^0.1`. For development use Composer path repositories pointing at the module directories and set explicit local versions through the repository's `options.versions`. Keep one copy of each module.

Manual development copies go under `app/code/KramKit/AiAssistant` and optionally `app/code/KramKit/Core`. Install the dependencies from the respective manifests through the Magento root project. Check for custom changes and duplicate registration before replacing an older copy. Review the site's pending migrations and recovery plan before running setup. On a clean test installation with both packages and Free Gift, run the following from the Magento root.

```sh
bin/magento module:enable KramKit_AiAssistant KramKit_Core KramKit_FreeGift
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html full_page
```

For standalone use, omit the other module names. Keep the Admin locale's assets in normal deployments. Follow the [implementation status](docs/STATUS.md) for the tested environment.

## Permissions and privacy

Stores → Configuration → General → KramKit AI Assistant controls the launcher, all-page visibility, AI questions, optional ticket reply checks, local product suggestions and routing. Disable AI questions to keep local tools and tickets available. Disable Assistant to hide its UI and block requests without removing required Composer dependencies. Manage Core consent separately. A personal key stays encrypted locally. Do not type credentials, customer records or other sensitive information in chat. Pattern checks reject common sensitive input but cannot identify every personal detail.

Health reads the last successful cron timestamp and permitted index and cache states. It highlights actionable findings based only on these visible signals; the timestamp does not prove that all cron jobs work. Review and confirm maintenance separately. Index rebuilds use Magento's normal invalid-index cron job. Cache cleaning targets one permitted type. These maintenance actions affect the whole installation and cannot be undone through a settings plan.

Local product suggestions are off by default. An administrator can enable them in Assistant configuration. When an operator selects a suggestion in the widget, the Assistant considers a small set of products related to the current installed product, skips installed products and uses only the bundled catalog. Offers are limited to one per Admin session, at least 14 days apart and at most two per UTC calendar month across the installation. The local database retains the offer counters; the Admin session tracks its own offer; disabling the setting stops new offers. No purchase or network request is made.

Tickets lets an authorized operator review the exact support message and module context before sending. The server must acknowledge delivery. Recheck ticket history after a timeout. Ticket access and unread checks require a connected support service but no AI credential.

### Report a problem

Choose **Report an issue** below an answer or local search result, or open **Tickets**. The shortcut copies only your question into a draft. Select the affected enabled KramKit module or choose a general Magento issue. Describe what happened, the steps to reproduce it and the expected result. Remove customer details and credentials. Review the message and confirm it once to send it.

Support, bug reports, configuration help and Magento diagnostics offer **Include diagnostics for this ticket**. The basic ticket contains Magento and selected module versions when known. The expanded review lists enabled KramKit modules and their verified versions, including unknown versions, PHP, Magento edition, deployment mode, Admin action, configuration scope and available locale, currency and theme. An authorized operator can also share a summary of the last successful cron run and the permitted cache and indexer states. A recent run means at least one job succeeded within 24 hours.

For supported modules, the review includes effective on/off values from the selected module's Assistant profile if your role can configure it. It excludes text settings and storage paths. Clear the checkbox to omit the expanded snapshot. Replies and feature or service requests never attach it automatically. This one-time support submission does not enroll the store in inventory synchronization or send diagnostic data to a model. It excludes logs, customer records, page URLs and credentials. Install the matching Core update before sending a detailed report.

## Engineering references

- [Architecture and boundaries](docs/ARCHITECTURE.md)
- [Implementation plan](docs/ROADMAP.md) and [verification evidence](docs/STATUS.md)
- [Product coverage and local profiles](docs/AUTO-CONFIGURATION.md) and [module integration contract](docs/ACTIONS.md)
- [Personal and shared routing](docs/PROVIDERS.md) and [model availability review](docs/MODELS.md)

The companion Core package owns the Central API v1 contract in `docs/CENTRAL-API.md`.
