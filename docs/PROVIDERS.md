# AI providers

Use the default scope under **Stores → Configuration → General → KramKit AI Assistant → AI routing**. The **Allow AI questions** setting controls whether the assistant can send AI chat requests. The product’s local guidance and tools are available through their own permissions.

## Personal API

1. Open an account at a supported service. Confirm that API use, the model, and its selected output format are available in your region. Check current account pricing, quotas, and data processing terms.
2. Create a dedicated API key with access to the chosen model. For Workers AI, also obtain the Cloudflare account ID and scope the token to that account.
3. Select **Personal API only** and your provider. Enter the exact model ID and select **JSON schema** or **Function call** based on the model and adapter. For an OpenAI-compatible service, enter the full public HTTPS URL ending in `/chat/completions`.
4. Save the API key in **Personal API key** and send a short question in the assistant to verify the settings. Magento encrypts the key on save. The assistant decrypts it in memory for the selected provider’s authentication header. Keep credentials out of chat, tickets, and request context.

Personal AI requests use the selected API exclusively. An invalid key, an unsupported model, a provider outage, or exhausted quota produces an error in Magento. The KramKit gateway remains available for other independently permitted operations. To switch to shared AI, clear the personal key and select **KramKit gateway with installation consent**. Shared AI is blocked while a personal key is saved.

| Provider | Output format and setup |
| --- | --- |
| Groq | Use **JSON schema** on an eligible model or **Function call** on a model that supports a forced named tool. [GroqCloud console and API keys](https://console.groq.com/keys) |
| Cloudflare Workers AI | Use **JSON schema** with a compatible Workers AI model. Enter its full model ID and the 32-character Cloudflare account ID. [Cloudflare dashboard](https://dash.cloudflare.com/), [Workers AI JSON Mode](https://developers.cloudflare.com/workers-ai/features/json-mode/) |
| OpenRouter | Choose a model and provider route that support the selected output parameters. The adapter requires the upstream route to honor the request parameters. [OpenRouter keys](https://openrouter.ai/settings/keys), [OpenRouter models](https://openrouter.ai/models) |
| Google Gemini | Use a Gemini model that supports structured JSON or forced function calling. Enter the model ID from Google AI Studio. [Google AI Studio API keys](https://aistudio.google.com/app/apikey), [Gemini structured output](https://ai.google.dev/gemini-api/docs/structured-output) |
| OpenAI | Use a Chat Completions model that supports strict JSON schema or strict tool definitions. [OpenAI Platform API keys](https://platform.openai.com/api-keys), [OpenAI structured outputs](https://platform.openai.com/docs/guides/structured-outputs) |
| Anthropic | Use a Messages API model with structured JSON outputs or strict tool use. [Anthropic Console](https://platform.claude.com/), [Claude structured outputs](https://platform.claude.com/docs/en/build-with-claude/structured-outputs) |
| Other OpenAI-compatible API | Use a service that supports Bearer authentication, the Chat Completions request and reply format, and `response_format` of type `json_schema` or named `tool_choice`. Confirm the model’s support and account setup with the service operator. |

Model and format support depends on the provider, model version, region, and account. The adapter sends the schema with the request and requires the expected reply format. Magento validates the returned JSON against the current schema. Providers must supply a decision of `answer`, `clarify` or `propose`. Only a proposal for editable settings can start the [local review](ACTIONS.md#reviewing-an-ai-proposal).

## Shared gateway

Shared is the default route. Access requires approval for the closed development pilot. Use these steps for the approved installation.

1. Install Core alongside the Assistant. The deployment operator provides an environment-specific signing seed. Give the connection manager the KramKit Connection permission. Give authorized users the Assistant chat permission separately.
2. Open **System → Tools → KramKit Connection**. Have the operator verify the store and public key. Never share the signing seed.
3. Sign in to KramKit.com as the workspace owner. Within ten minutes, open **My workspace → Shared AI for Magento** and check the environment, processing region and fingerprint against the approved store. Authorize chat and enter the one-time code in Magento within five minutes. Confirm chat locally. Support access is optional and can be approved separately. Match the selected permissions on both screens.
4. Keep AI questions enabled. A previous personal key must be cleared before switching to the gateway. Ask one question. Reconnect after 30 days or key rotation. Disconnect from Magento and revoke any unconfirmed access or pending codes from the workspace.

The bundled client reports shared AI as unavailable until a gateway is connected and authorized. Shared provider keys are confined to the gateway. Magento sends the prepared messages and reply schema. The gateway authenticates the installation and enforces consent, client isolation, rate limits, provider quotas, model eligibility, and budget policy.

The shared pilot uses one approved paid route. A free model cannot take over if the route fails. A paid attempt requires a verified installation allowance and a server-side reservation within the installation and global daily limits and the cumulative pilot budget. A timeout retains the reservation and returns no proposal. A refusal stops routing. If the gateway denies access or exhausts the allowance, Magento reports the error and points the administrator to personal API setup. Magento sends one shared request per question. A connection change starts a new conversation. Multiple stores can share a provider account without sharing their chat history.

If an answer reaches the provider's output limit, the Assistant discards the partial reply. Ask about one setting at a time. After a gateway timeout, wait at least a minute before repeating the question. Both errors leave the configuration unchanged. A clarification can include a reason why the current module cannot perform an operation. The Assistant keeps this explanation and adds a question if needed. Only a validated proposal can open a review with an Apply button.

## Request controls

Magento serializes requests for each route through its lock manager and permits ten attempts per rolling minute per route. The cache stores attempt timestamps and circuit state. Quota responses pause the route for at least two minutes and respect a longer provider `Retry-After`. Three temporary failures or malformed responses without a successful reply open the circuit for at least one minute. A successful request resets it. Magento retries one proven pre-submission connection failure on the personal route. To repeat a timed-out or rate-limited request, send it again after any applicable cooldown.

Personal requests use verified public HTTPS on port 443. The transport rejects internal and special-purpose addresses, checks all returned DNS addresses, and pins a checked address while keeping the original hostname for TLS verification. Resolutions follow the deployment’s DNS resolver timeout. The connection and request use four-second and twenty-second cURL timeouts. The client connects directly and rejects redirects. The compatible endpoint accepts a DNS hostname and path without credentials, query strings, or fragments.

The personal transport limits the request and response body to 128 KiB and caps requested output at 4,096 tokens. Magento applies a separate 64 KiB limit to extracted assistant JSON. Use shared cache and lock backends when Magento runs across multiple nodes. Cache clearing resets local rate and circuit state. Provider account quotas and gateway approval remain authoritative.
