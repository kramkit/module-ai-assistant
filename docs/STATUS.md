# Implementation evidence

Closed trial, 24 December 2026. Assistant 0.1.1 defaults to local guidance. The Core inventory scope is independent of chat consent. The original development checks below used 0.1.0 for both base packages. No publication, production credentials, billing approval or hosted service is implied.

| Area | Observed result |
| --- | --- |
| Website coordination | The catalog provides product identity and release information. Local Magento descriptors and permissions determine which settings can be changed. This boundary applies to all 26 products. The development catalog correlates the package and Magento names for all 26 products and add-ons. Public availability requires separate release evidence. |
| Composer | 28 source manifests validated. Offline dependency resolution against the installed Magento package metadata passed for standalone Assistant and for Free Gift plus Blog together. The second graph contains one Core and one Assistant. No marketplace or repository publication was performed. Existing historical ZIPs are unchanged. |
| Magento runtime | Magento Open Source 2.4.9, PHP 8.4.18, local developer mode. Both modules enabled, DI compilation passed. The installation reported 18 enabled KramKit modules, 13 with verified local versions. Release-specific knowledge is excluded for unknown versions. The two required tables were created using Magento declarative schema operations. Three unrelated pre-existing schema differences remained untouched. |
| Automated checks | 144 Assistant and Core unit tests with 939 assertions passed. The new scope and profile matrix covers all 26 products. The 49 XML files added or modified for this expansion passed Magento schema checks. PHP 8.5 syntax checks, JavaScript syntax and the Magento coding standard error check passed. The error check excludes style warnings. No PHP 8.5 runtime claim is made. |
| Integration | Admin block and configuration form rendered. POST with a valid form key succeeded. Missing or invalid keys, unissued page tokens, unknown operations, forged ticket confirmation, unsupported paths, wrong types, stale plans and replay were rejected. Disabled and all-page behavior were exercised. Index and cache reports read live local state. |
| [Auto-configuration](AUTO-CONFIGURATION.md) | On 16 installed products the test selected each applicable scope, built local suggestions and AI field schemas, applied controlled changes to 31 distinct fields, verified the effective native values and restored the original values and inheritance. It exercised Store Health timing at two scopes. Ten missing payment adapters used their actual source XML in an isolated configuration structure, with real database preview, apply and rollback for one field each. The installed registry denied those missing adapters. Test records were removed. |
| Checkout | 273 PHP tests with 2,451 assertions and 23 frontend tests passed. Missing provider classes initially blocked 68 tests. Isolated official connector packages and Magento-generated factories resolved these dependencies without altering the working installation. Provider interactions were simulated. No transaction or hosted checkout was attempted. |
| Free Gift | The local advisor generated a review. A controlled personal-provider transport returned a structured two-placement proposal. Native Magento settings stayed unchanged before confirmation, changed after approval, then returned to their inherited values on rollback. Test records were removed and absence of placement overrides verified. |
| Browser | An isolated replay of Magento-rendered markup, real widget JavaScript and local read-only controller responses verified opening, local search, five field states, Health and close. A second browser fixture exercised the product picker, preview, simulated apply and undo, and removal of stale plans after switching products. The authenticated browser login and live remote requests were outside these checks. |
| Connections and providers | Offline fixtures cover installation consent and environment binding, ETag refresh, deltas, last-good data, seven provider choices, malformed outputs, quota handling, timeout and routing isolation. The [candidate review](MODELS.md) records route restrictions. No live provider completion or shared budget was used. |
| Support | Local fixtures covered case preview, create, list, reply, unread notification, ownership partition and denied or offline calls. Real support delivery awaits the service. |
| Future work | Feature demand collection and proactive campaigns have contracts and local recommendation limits. They are inactive. |

## Authenticated Admin verification

The [browser results](ADMIN-ACCEPTANCE.md) cover a new installation with all 26 products enabled. A separate database observer checked all 41 configuration paths after each preview, confirmation and undo. The 27 plans were rolled back with no remaining overrides or refreshes. These results extend the earlier partial-installation and browser fixture checks above.

The updated Assistant and Core passed 165 unit tests with 1,116 assertions. The shared client distinguishes upstream timeouts from replies cut short at the provider output limit. Magento retains the reason for a clarification when it needs to add a question. The shared and personal instructions now distinguish a missing feature from an available setting that requires clarification.

## Clarification checks for 0.1.1

In an isolated two-turn review, GPT-6 Luna asked for clarification on 24 of 26 ambiguous requests. Layer Navigation received a premature preview and Store Health received an explanation without a question. The revised instructions require a clear target and desired state, and restrict visibility questions to the available choices. On the same scenarios the model then asked for clarification in all 26 cases, with two questions in the Checkout reply. A separate six ambiguous requests also received questions. Some questions still narrowed the possible choices too far.

Both rounds produced the exact 39 requested field changes after explicit follow-up. The six additional follow-ups matched all seven requested changes. Two further conversations about current behavior and keeping existing values produced no proposals. These checks used actual model replies, synthetic snapshots, the shared route instructions, the gateway validator and the local proposal and preview code. No provider API calls, live Magento writes or administration sessions were involved. The 159 Assistant and Core unit tests passed with 1,069 assertions.

## Reproduce on disposable development data

Use a source checkout containing all product directories and a Magento project with development dependencies. From the module workspace run the following with the Magento root in `MAGENTO_ROOT`.

```sh
"$MAGENTO_ROOT/vendor/bin/phpunit" --no-configuration --do-not-cache-result \
  --bootstrap modules/KramKit_Core/Test/Unit/bootstrap.php \
  modules/KramKit_AiAssistant/Test/Unit modules/KramKit_Core/Test/Unit
```

Install the development copies on an isolated developer-mode store. It needs Free Gift, a populated catalog, enabled campaigns, an unrestricted test administrator, an offline Core connection and inherited product and category placements. The test writes and restores real configuration, refreshes caches and removes only its own action records. Run it from the Magento root. The arguments are the fixture administrator and store view IDs.

```sh
KRAMKIT_ASSISTANT_TEST=disposable php app/code/KramKit/AiAssistant/Test/Integration/admin.php 1 1
```

Run the installed product checks from the same disposable root. The test requires at least two enabled products, an unrestricted fixture role, a populated catalog and writable, unlocked settings. It intentionally toggles fields and should never run on a production database. For the additional adapter fixtures, set `MODULES` to the absolute path of the source workspace's `modules` directory and enable Checkout. Omit the final flag to exercise installed products alone.

```sh
KRAMKIT_ASSISTANT_TEST=disposable php "$MODULES/KramKit_AiAssistant/Test/Integration/products.php" 1 1 --adapter-fixtures
```

## Shared gateway verification

The KramKit.com development project implements signed chat-only enrollment, owner revocation and server-managed routing. See its `docs/AI-GATEWAY.md` for operator review and offline checks. The cross-language test drives the PHP client through code exchange, 26 signed questions, 41 validated field proposals, disconnect and denial after disconnect. It uses the source profiles, a fixture permission policy, synthetic field values, an in-memory Magento state store and simulated upstream replies. It does not write product settings. The website tests cover distinct organizations, simultaneous reservations, free fallback, paid exhaustion and revocation during dispatch. The account form was exercised at 390 and 1280 pixels. A disposable combination of the current website catalog and the gateway passed 100 Django checks, including the 26-package source inventory.

After refreshing both development copies and compiling dependency injection, the Admin layout rendered the connection form for the fixture administrator. The menu permission, form key, public fingerprint and absence of a private seed in the output were verified. Without a signing seed, the page no longer offered code entry. No store configuration was written.

For the connection page, run this separate test on the disposable developer-mode store with an unrestricted fixture administrator and no existing connection. The synthetic signing seed exists only in that CLI process.

```sh
KRAMKIT_ASSISTANT_TEST=disposable php app/code/KramKit/Core/Test/Integration/connection.php 1
```

## Development coverage check, 2 January 2027

The bundled catalog covers 76 modules and add-ons. All have setup and verification guidance for a known release. The 75 modules with local release markers have change notes. Luma CSP uses the published guide version and has no release notes in this catalog. An installation with an unknown version receives general information only.

A disposable Magento development copy exercised 39 distinct fields across 21 installed products. Ten additional payment adapter fixtures used their Magento configuration XML. All 49 fields went through preview, confirmation and rollback. The shared gateway test uses the current configurable product set and simulated provider replies. The local catalog test checks module identities and release guidance against sibling sources.

## Outstanding acceptance

The gateway has no public activation or live model acceptance. A separate service release needs an authorized API host, reviewed private provider accounts and allowances, tested regional eligibility and a controlled model request. Repeat the isolation and quota checks with two independently approved test environments. Verify the catalog and a human support reply with AI disabled when those services are released. Verify a clean Composer installation and upgrade from the real repository. Run the complete Admin flow with a real authorized model and the supported Adobe Commerce matrix before claiming production compatibility.

The available actions are limited to the 49 reviewed settings in the product matrix. Verify end-to-end payments separately with each official connector in its approved test environment. New rule creation, arbitrary entity editing, automated third-party alternative matching, live recommendation delivery and deployment automation are outside this build. A local diagnostic report does not prove a scheduled reindex finished. Verify maintenance on a suitable isolated workload before relying on it.
