# MartLLM AI Provider

Adds **MartLLM** (`https://api.martllm.com/v1`) as a Cloud AI language model provider under
**AI → Cloud services**. This is a zero-code declarative `hooks.ai_provider` plugin: enabling it
registers the provider in both the portal and the `aipbx-ai` service automatically without
restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **MartLLM** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **MartLLM**, paste your API key from [MartLLM Dashboard](https://martllm.com/signup?ref=agent:aipbx&next=/dashboard/keys), and click **Test**.
4. Choose any model returned by MartLLM's public `/v1/models` list (default: `google/gemini-3.5-flash-lite`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://api.martllm.com/v1/chat/completions` (`X-Title: AiPBX`, Bearer auth)
- **Model discovery:** `GET https://api.martllm.com/v1/models` (public, no API key sent)
- **Connection test:** `GET https://api.martllm.com/v1/balance` (reports prepaid `available_usd` balance)

## Disabling or Removing

Disabling the plugin hides MartLLM from **AI → Cloud services** without deleting your saved
encrypted API key; re-enabling restores existing accounts.

## Verification

- Validated declaratively with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
- Mocked unit-test coverage in AiPBX core (`CloudAiServiceTest`, `PluginAiProviderTest`, `test_cloud_llm.py`, and `test_check_plugins.py`) verifies chat headers, public model discovery, prepaid USD balance formatting, and runtime registry sync.
