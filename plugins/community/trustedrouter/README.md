# TrustedRouter AI Provider

Adds **TrustedRouter** (`https://api.trustedrouter.com/v1`) as a Cloud AI language model provider
under **AI → Cloud services**. This is a zero-code declarative `hooks.ai_provider` plugin: enabling
it registers the provider in both the portal and the `aipbx-ai` service automatically without
restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **TrustedRouter** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **TrustedRouter**, paste your API key from [TrustedRouter Console](https://trustedrouter.com/console/api-keys?utm_source=aipbx), and click **Test**.
4. Choose any text model returned by TrustedRouter's public `/v1/models` list (default: `google/gemini-3.5-flash-lite`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://api.trustedrouter.com/v1/chat/completions` (`X-Title: AiPBX`, Bearer auth)
- **Model discovery:** `GET https://api.trustedrouter.com/v1/models?output_modalities=text&view=compact` (public, no API key sent)
- **Connection test:** `GET https://api.trustedrouter.com/v1/key` (reports `data.limit_remaining`)

## Disabling or Removing

Disabling the plugin hides TrustedRouter from **AI → Cloud services** without deleting your saved
encrypted API key; re-enabling restores existing accounts.

## Verification

- Validated declaratively with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
- Mocked unit-test coverage in AiPBX core (`CloudAiServiceTest`, `PluginAiProviderTest`, `test_cloud_llm.py`, and `test_check_plugins.py`) verifies chat headers, public model discovery, key-limit test formatting, and runtime registry sync.
