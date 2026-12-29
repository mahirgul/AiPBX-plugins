# OpenRouter AI Provider

Adds **OpenRouter** (`https://openrouter.ai/api/v1`) as a Cloud AI language model provider under
**AI → Cloud services**. This is a zero-code declarative `hooks.ai_provider` plugin: enabling it
registers the provider in both the portal and the `aipbx-ai` service automatically without
restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **OpenRouter** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **OpenRouter**, paste your API key from [OpenRouter Keys](https://openrouter.ai/keys), and click **Test**.
4. Choose any model returned by OpenRouter's public `/api/v1/models` list (default: `google/gemini-2.5-flash`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://openrouter.ai/api/v1/chat/completions` (`json_mode: true`, `X-Title: AiPBX`, Bearer auth)
- **Model discovery:** `GET https://openrouter.ai/api/v1/models` (public, no API key sent)
- **Connection test:** `GET https://openrouter.ai/api/v1/key` (reports `data.limit_remaining`)

## Verification

- Validated declaratively with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
- Mocked unit-test coverage in AiPBX core (`CloudAiServiceTest`, `PluginAiProviderTest`, `test_cloud_llm.py`, and `test_check_plugins.py`).
