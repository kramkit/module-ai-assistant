# Release notes

## 0.1.3 · 2027-01-02

Restore offline setup, verification and change notes for the stable versions of AI Assistant, Core, AJAX Cart, Company Accounts, Configurable Product Matrix, Product Reviews and Request a Quote. The bundled Request a Quote guide explains inventory compatibility and concurrent checkout. Earlier version guides remain available.

Update AI Assistant alongside Core 0.1.2 and clear the Magento configuration cache. No schema, permissions or provider configuration changes are required.

## 0.1.2 · 2027-01-02

Find setup, release notes and verification instructions for the installed product version after a public catalog refresh. Product, Magento module and Composer package names can all be used to find a guide. Review optional diagnostics and reproduction steps before submitting a support request.

Install alongside Core 0.1.2. The release checks covered the store connection, Magento Admin and scoped configuration apply, readback and revert across five product integrations. See [release verification](README.md#release-verification) for the tested Magento stack.

## 0.1.2-rc.3 · 2027-01-02

Keep the installed release notes in the four excerpts sent to the Assistant when a synchronized overview also matches the product name. A question in another language can now use the matching setup, release notes and verification instructions without increasing the request size limit.

Test with Core 0.1.2-rc.2 on staging. Refresh the catalog, then ask what changed in an installed module. Compare the answer with the linked guide for that version. Configuration permissions, approvals and stored values are unchanged.

## 0.1.2-rc.2 · 2027-01-02

- Expand bundled guidance to 76 modules and add-ons. Installed modules can also supply their own local guides. Use matching release notes and verification steps when a synchronized catalog is incomplete.
- Support 49 reversible settings with current product profiles, including eight new display options across five modules.
- Check for stale values before showing local recommendations. Skip catalog size queries when a local rule has no use for them.

## 0.1.2-rc.1

Search offline by product name, Magento module name or Composer package. Local help covers 63 products and add-ons, including 37 with guidance only. Configuration guides require an exact installed version. When a public snapshot omits setup instructions, the Assistant can use a matching bundled guide.

- Keep the previous candidate guides alongside stable setup instructions for Cron & Queue Manager, EU Product Safety and its feed adapter, Product Alerts, Product Grid, Product Reviews, Shipping Table Rates and URL Rewrite Repair.
- Keep follow-up questions with the product being discussed. Asking about a different product clears earlier turns and does not expose editable fields from the current page.
- Include setup and verification excerpts even when a question in another language has no keywords in common with the English guide.
- Recognize Cookie Consent and bundled package names while continuing to reject unknown long identifiers and credentials.
- Make the launcher available when the widget is ready to handle a click.
- Start a reviewed problem report from search or chat. Include optional steps, expected results and a per-ticket snapshot of enabled KramKit versions, Magento and PHP, scoped configuration context and permitted health indicators.

Test in staging with Magento Open Source 2.4.9 and PHP 8.4. Follow the [installation steps](README.md#installation), refresh Admin static assets and clean the configuration and layout caches. Update Core alongside the Assistant for public catalog synchronization. No new configuration permissions or schema changes are required when upgrading from 0.1.1. Shared AI and ticket delivery need separate access.

## 0.1.1

Introduced the public Magento Admin package with local guidance, reviewed configuration changes, diagnostics and optional online assistance.
