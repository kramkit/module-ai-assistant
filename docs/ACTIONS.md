# Configuration action integrations

The Assistant converts a command into a preview through a module's registered configuration provider.
Magento applies the plan only when its owner confirms the plan ID in the Admin. The server checks permissions,
scope, registered aliases, current configuration and dependency rules at confirmation.

## Reviewing an AI proposal

The assistant can answer a question, request clarification or propose specific changes. If the request leaves a choice open, the assistant should ask which setting and state you want. For example, payment guidance can be shown or hidden. Its text cannot be edited here. A clarification creates no plan, even if the provider also returns proposed edits. Answer in the same thread. The next request reads permissions and current settings again. A new question removes older pending Apply controls from the conversation. Recent plans remain available for separate review in Settings until they expire.

For example, if the administrator asks to change gift visibility without naming a placement, the assistant should ask which pages should show the offer. A request to show gifts in the cart only can then be checked against the current store view. The card shows the module, scope, before and after values and inheritance. Check them against the request before choosing **Apply all changes**.

The engine compares the settings it used for the recommendation with the locked snapshot before creating the plan. A changed value, a change in inheritance, a changed field definition or permission, or a redundant assignment prevents the entire AI plan. Magento validates the plan again at confirmation. A model can still misunderstand an instruction even when every field is valid. If the proposal is wrong, leave it unapplied and clarify the request.

## Choose an integration

The [product matrix and local profile format](AUTO-CONFIGURATION.md) describe the declarative integration used by 25 products. Use the following PHP extension when you need product-specific decisions or dependencies. Both integrations share the registry, schema, plan lifetime and transaction.

## Register a provider

Create a provider with a public `getDefinition(): array` method. Providers packaged with a hard dependency on
the Assistant can implement `KramKit\AiAssistant\Api\Action\ConfigurationProviderInterface`. An optional
integration uses the same method signature and can install independently.

Register the provider in the owning module's `etc/adminhtml/di.xml`.

```xml
<type name="KramKit\AiAssistant\Model\Action\ProviderRegistry">
    <arguments>
        <argument name="providers" xsi:type="array">
            <item name="KramKit_Example" xsi:type="object">KramKit\Example\Model\Assistant\ConfigurationProvider</item>
        </argument>
    </arguments>
</type>
```

Return the product configuration section's ACL resource and explicit field definitions. Each alias maps to an
owned `core_config_data` path, its allowed Magento scopes, and a JSON Schema fragment.

```php
return [
    'acl' => 'KramKit_Example::config',
    'fields' => [
        'show_banner' => [
            'path' => 'kramkit_example/general/show_banner',
            'scopes' => ['default', 'websites', 'stores'],
            'schema' => ['type' => 'boolean', 'title' => 'Show banner'],
        ],
    ],
    'cache_types' => ['block_html', 'full_page'],
];
```

Register public, non-sensitive scalar fields whose values can be written and restored as ordinary Magento
configuration rows. Paths must live in a KramKit section whose installed Magento resource matches the provider ACL. Ordinary fields must be text or select fields with explicit scope visibility on the section, group and field. Booleans must use the Magento Yes/No source. The two Checkout remaps and the seven reviewed scalar validators in FieldPolicy are exact exceptions to plain storage. The same validator runs on preview, confirmation and rollback. Other remaps or backend classes are rejected. The storage supports
boolean, integer, number and string fields. Add scalar enums and numeric or string length bounds as needed.
Choose fields that can be applied without a Magento backend model, external side effect or business-data
migration. Omit `cache_types` for settings that do not affect block or full-page cache.

When an integration has business dependencies, add
`validate(array $current, array $proposed, string $scope, int $scopeId): void`. This method receives the effective
values of all registered fields for the selected scope. Keep the validator read-only and raise a translated
`LocalizedException` if the candidate violates a dependency. The engine calls it for preview, apply and
rollback. Hard dependencies can implement `ConfigurationValidatorInterface`.

## Confirmation and rollback

1. Request capabilities with a module name, Magento scope and numeric scope ID. Use ID `0` for `default` and a
   positive website or store view ID for `websites` or `stores`. The response includes effective values,
   inheritance, writability, and the JSON Schema for a change object keyed by alias.
2. Submit the proposed change object to preview. The response includes a 15-minute confirmation deadline and
   each effective change. An equal effective value preserves its existing inheritance state.
3. Display the changes and confirm using the opaque plan ID. The transaction locks the plan, scope hierarchy,
   and affected module configuration keys and verifies the snapshot. It saves the configuration and audit
   transition together. Rollback restores each previous explicit value or removes the override created by apply.
4. Reload the five most recent visible plans for the current administrator, module and scope to recover
   rollback IDs. Applied plans can be rolled back when the applied snapshot still matches Magento.

The engine checks the Assistant's use and apply permissions and the native Magento configuration and product
section permissions. Restricted Adobe Commerce store-scope roles cannot run this engine. File- or
environment-managed fields stay read-only. Preview and apply reject stale configuration or scope data, and
rollback preserves intervening edits by rejecting a stale applied state.

Magento refreshes its configuration and relevant presentation caches and signals queue consumers after commit. Layered Navigation also receives its scoped configuration change event for listing cache tags.
If a response reports `refresh_pending`, repeat the same action with its ID to retry the refresh. The
configuration transition remains recorded and the retry repeats only the refresh. The audit table keeps the
administrator ID, scope, approved changes and before/after snapshots. Expired pending plans are hidden from
history.

## Free Gift

Free Gift exposes these boolean fields at default, website and store-view scopes.

| Alias | System configuration field |
| --- | --- |
| `header` | Gift shortcut |
| `product` | Product page preview |
| `category` | Category campaign banners |
| `cart` | Cart reward picker |
| `checkout` | Checkout reward picker |

Campaign enablement, promotional rules and gift card denominations remain in Free Gift's native Admin
workflows. The provider adds no Assistant dependency to Free Gift's storefront or Admin configuration.
