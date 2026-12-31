# AI API (aiapi.network) AI Provider

Adds **AI API (aiapi.network)** (`https://api.aiapi.network/v1`) as a Cloud AI language model provider
under **AI → Cloud services**. This is a zero-code declarative `hooks.ai_provider` plugin: enabling
it registers the provider in both the portal and the `aipbx-ai` service automatically without
restarting `aipbx-ai`.

Requires **AiPBX 1.87.0+** and the bundled **Cloud AI (`aicloud`)** plugin.

## Setup

1. Install and enable **AI API (aiapi.network)** under **Integrations → Plugins**.
2. Open **AI → Cloud services** and click **Add**.
3. Select **AI API (aiapi.network)**, paste your API key from [aiapi.network/keys](https://aiapi.network/keys), and click **Test**.
4. Choose a text model from the list your key can use (default: `deepseek-v4.1-flash`) and save.

## Capabilities & Endpoints

- **Chat / LLM:** `POST https://api.aiapi.network/v1/chat/completions` (`X-Title: AiPBX`, Bearer auth)
- **Model discovery:** `GET https://api.aiapi.network/v1/models` (Bearer auth; the list is not public, so the plugin sets no `model_list`)
- **Connection test:** `GET https://api.aiapi.network/v1/credits` (reports `balance_usd`). A sub-key cannot read
  the balance and gets a 403 here, so use a main key.

## Disabling or Removing

Disabling the plugin hides AI API from **AI → Cloud services** without deleting your saved
encrypted API key; re-enabling restores existing accounts.

## Verification

- Validated with `scripts/check_plugins.py` and packaged via `scripts/build-catalog.php`.
