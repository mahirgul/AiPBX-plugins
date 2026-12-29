# NVIDIA NIM Cloud AI Provider

Adds **NVIDIA NIM (`build.nvidia.com`)** (`https://integrate.api.nvidia.com/v1`) as a Cloud AI
language model provider under **AI → Cloud services**. This is a zero-code declarative
`hooks.ai_provider` plugin: enabling it registers the provider in both the portal and the `aipbx-ai`
service automatically without restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **NVIDIA NIM** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **NVIDIA NIM (build.nvidia.com)**, paste your API key from [NVIDIA Build API Keys](https://build.nvidia.com/settings/api-keys), and click **Test**.
4. Choose a model (default: `meta/llama-3.3-70b-instruct`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://integrate.api.nvidia.com/v1/chat/completions` (Bearer auth)
- **Model discovery:** `GET https://integrate.api.nvidia.com/v1/models` (Bearer auth)
- **Connection test:** Short live chat test through the AiPBX AI Gateway

## Verification

- Validated declaratively with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
- Mocked unit-test coverage in AiPBX core (`CloudAiServiceTest`, `PluginAiProviderTest`, `test_cloud_llm.py`, and `test_check_plugins.py`).
