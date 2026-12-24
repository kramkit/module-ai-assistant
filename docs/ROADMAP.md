# Magento Admin Assistant implementation plan

## Starting point

The 26 products, checkout adapters and companion packages share the Core connection and one Assistant. Their offline storefronts must stay independent. Blog already guards public HTTPS writing requests, Email Studio has its own editing workflow, Store Health reports store-level findings and Free Gift declares scoped placement flags. Preserve those specialized features and reuse their platform conventions, Magento ACL, encrypted configuration, Magento indexer and cache services and the existing Free Gift display configuration. Do not reuse merchant writing credentials for general Admin assistance.

## Work order and acceptance

| Client priority | Work and verification | KramKit service dependency |
| --- | --- | --- |
| P0 | Ship two independent packages. Require Core from each product. Resolve two products together and the assistant alone. Load Admin assets only on permitted pages. Test the disabled state, consent, encrypted keys, personal-only routing, offline responses and catalog recovery. | P2 distribution, P3.1–3.2 connection (R10/R21), P5 hosted AI (R15) |
| P1 | Bind a page and store scope to the current administrator. Retrieve exact-version evidence, accept schema-bound proposals, preview once, apply an unchanged plan and restore inherited values. Exercise [all 26 integrations](AUTO-CONFIGURATION.md), including their scope restrictions, local suggestions, invalid commands, ACL, stale plans and replay. | Catalog identities and reviewed knowledge from P1/P5 (R13/R47). Changes are always local. |
| P2 | Search for relevant products and services, excluding installed products. Check cron, caches and index state. Review and authorize bounded maintenance separately. | Catalog publication and approved service pages. No purchase or deployment authority. |
| P3 | Review a sanitized case before submission. Support asynchronous replies and unread notices without an AI call. Test contract fixtures and disconnected behavior. | P4.3/P5.2 support intake, actor and installation isolation (R26/R27) |
| P4 | Link a consented, minimal need to its installation after a catalog check. Group similar needs and notify the requester on a verified release. | Future demand and feedback service. Keep delivery disabled until tested. |
| P5 | Enforce local opt-out, relevance and frequency ceilings before displaying a personalized recommendation. Keep replies outside promotional limits. | Future P5 communication service (R20). Do not display campaigns during the pilot. |

See [implementation evidence](STATUS.md). These client priorities are separate from the seven website phases. Neither an installed client nor a passing fixture opens a hosted service.
