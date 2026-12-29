# Cohere AI Provider

Adds **Cohere** (`https://api.cohere.com/compatibility/v1`) as a Cloud AI language model and
embeddings provider under **AI → Cloud services**. This is a zero-code declarative
`hooks.ai_provider` plugin: enabling it registers the provider in both the portal and the `aipbx-ai`
service automatically without restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **Cohere** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **Cohere**, paste your API key from [Cohere Dashboard](https://dashboard.cohere.com/api-keys), and click **Test**.
4. Choose a model (default: `command-a-03-2025`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://api.cohere.com/compatibility/v1/chat/completions` (Bearer auth)
- **Embeddings:** `POST https://api.cohere.com/compatibility/v1/embeddings` (Bearer auth)
- **Model discovery:** `GET https://api.cohere.com/compatibility/v1/models` (Bearer auth)
- **Connection test:** Short live chat test through the AiPBX AI Gateway

## Verification

- Validated declaratively with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
- Mocked unit-test coverage in AiPBX core (`CloudAiServiceTest`, `PluginAiProviderTest`, `test_cloud_llm.py`, and `test_check_plugins.py`).
