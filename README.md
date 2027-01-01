# KramKit AI Assistant for Magento Admin

> [Guide](https://kramkit.com/extensions/#KramKit_AiAssistant) · [Installation](https://github.com/kramkit/module-ai-assistant/blob/v0.1.1/README.md#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/)

This free module adds a compact assistant to KramKit Admin pages and pages with KramKit blocks. It can also run independently. It supports [41 reversible settings across all 26 KramKit products and add-ons](docs/AUTO-CONFIGURATION.md). It makes no storefront network requests.

The 0.1.1 closed trial leaves AI questions and notifications off by default. The inventory connection does not grant chat or support access. Keep online features off during this trial. Existing operator settings are preserved.

## Try the local workflow

1. Install the packages on a development store and grant the Assistant permissions under System → Permissions → User Roles. Sign out and back in after changing a role.
2. Open Stores → Configuration and choose a KramKit section. Select the desired scope and save any pending native form edits before opening Assistant.
3. Open Settings, choose the product, then select Suggest settings locally. Read the trade-offs and check every proposed change. Alternatively, change specific checkboxes and select Review selection. A preview is valid for 15 minutes.
4. Select Apply all changes once. Review the actual result, then reload the native form. Use Settings → Recent plans → Undo this plan to restore the previous values and inheritance. A subsequent edit can invalidate a plan.
5. Try Ask → Search locally without a connection. For AI guidance, use [shared AI](docs/PROVIDERS.md#shared-gateway) on an authorized installation after service activation, or choose a [personal provider](docs/PROVIDERS.md). For Free Gift, ask “Optimize these placements for my store. Explain the checkout trade-offs.” If the assistant asks which placements you mean, reply in the same thread. The assistant reads the current settings again before showing a proposal. Check the product, scope, Before and After values, and inheritance. Only **Apply all changes** saves the reviewed plan.

## Shared AI without a provider key

The default route uses KramKit Core and an authorized workspace. The deployment operator supplies an environment signing key. After the store is verified, compare the fingerprint in **System → Tools → KramKit Connection** with **My workspace → Shared AI for Magento** in the KramKit account. Request the code there and confirm chat in Magento within five minutes. The owner can revoke access in the workspace. Local tools remain available without a connection. The gateway is currently in development and disabled on the public service.

## Installation

The source checkout targets a future Composer repository. Do not assume these package versions are public. Where both free packages are available, installing any current KramKit product requires Core, and Core installs the Assistant once. For a standalone Assistant, require only `kramkit/module-ai-assistant:^0.1`. For development use Composer path repositories pointing at the module directories and set explicit local versions through the repository's `options.versions`. Keep one copy of each module.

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

## Engineering references

- [Architecture and boundaries](docs/ARCHITECTURE.md)
- [Implementation plan](docs/ROADMAP.md) and [verification evidence](docs/STATUS.md)
- [Product coverage and local profiles](docs/AUTO-CONFIGURATION.md) and [module integration contract](docs/ACTIONS.md)
- [Personal and shared routing](docs/PROVIDERS.md) and [model availability review](docs/MODELS.md)

The companion Core package owns the Central API v1 contract in `docs/CENTRAL-API.md`.
