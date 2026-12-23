# mercurius-llm

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

A unified interface for calling large language models: messages, tools, streaming, token and cost accounting, errors and retries. Adapters: OpenRouter, the OpenAI API (Chat Completions and Responses), the Anthropic Messages API, Claude in Amazon Bedrock, the Gemini API and Gemini in Google Cloud (Vertex), the Kimi Platform and the Kimi Code subscription, the OpenAI-compatible providers of the Hermes list (DeepSeek, Z.AI, Alibaba, Groq, GMI, NVIDIA and others), xAI, MiniMax; other providers are added as adapters without changing the interface.

Part of [Mercurius](https://github.com/opencck/mercurius), an autonomous personal agent. The package does not depend on the Mercurius application and can be used on its own.

**Status:** early development.

**Stack:** PHP 8.2+, AMPHP v3 (`amphp/http-client` 5).

## Installation

Until the package is published on Packagist, install it from GitHub:

```bash
composer config repositories.mercurius-llm vcs https://github.com/opencck/mercurius-llm
composer require opencck/mercurius-llm:dev-master
```

## Usage

```php
use Amp\Http\Client\HttpClientBuilder;
use Mercurius\Llm\{ChatRequest, Message, RetryingClient, StreamEnd, TextDelta, ToolDefinition};
use Mercurius\Llm\OpenRouter\OpenRouterClient;

$llm = new RetryingClient(new OpenRouterClient(
    HttpClientBuilder::buildDefault(), // any HttpClient: route it through a proxy if needed
    getenv('OPENROUTER_API_KEY'),
    appName: 'My app',
));

$request = new ChatRequest('anthropic/claude-sonnet-4', [
    Message::system('You are a concise assistant.'),
    Message::user('What is the weather in Paris?'),
], tools: [
    new ToolDefinition('weather', 'Current weather in a city', [
        'type' => 'object',
        'properties' => ['city' => ['type' => 'string']],
        'required' => ['city'],
    ]),
], maxTokens: 1024, reasoningEffort: 'low');

// Whole answer at once
$response = $llm->complete($request);
$request = $request->withAddedMessages($response->toMessage());
foreach ($response->toolCalls as $call) {
    $args = $call->arguments(); // ['city' => 'Paris']; throws JsonException on malformed JSON
    $request = $request->withAddedMessages(Message::toolResult($call->id, '18°C, cloudy'));
}

// Streaming: consume to the end or cancel
foreach ($llm->stream($request) as $event) {
    if ($event instanceof TextDelta) {
        echo $event->text;
    } elseif ($event instanceof StreamEnd) {
        $usage = $event->response->usage; // tokens and cost in USD (when OpenRouter reports it)
    }
}
```

The calls block only the current fiber: run them inside the Revolt event loop (`Amp\async()`, an AMPHP server, `AsyncTestCase`).

## Main interfaces

| Type | Purpose |
|------|---------|
| `LlmClient` | `complete(ChatRequest, ?Cancellation): ChatResponse` and `stream(ChatRequest, ?Cancellation): iterable<StreamEvent>` |
| `ChatRequest` | Immutable request: model, messages, tools, `maxTokens`, `temperature`, `reasoningEffort`, `extra` (provider fields merged into the payload); `with*()` methods |
| `Message`, `MessageRole` | Conversation message and the role of a message: `system()`, `user()`, `assistant($text, $toolCalls)`, `toolResult($callId, $content)` |
| `ToolDefinition`, `ToolCall` | Tool description (JSON Schema); a call requested by the model with raw `argumentsJson` and `arguments(): array` |
| `ChatResponse` | Text, tool calls, `FinishReason`, `Usage`, model actually used, provider id, reasoning text |
| `Usage` | `inputTokens` (uncached), `outputTokens`, `cacheReadTokens`, `cacheWriteTokens`, `reasoningTokens` (part of output), `costUsd`; `plus()`, `promptTokens()`, `totalTokens()` |
| `StreamEvent` | `TextDelta`, `ReasoningDelta`, `ToolCallDelta`, and the final `StreamEnd` with the assembled `ChatResponse` |
| `LlmException`, `ErrorKind` | Classified failure (`auth`, `rate_limited`, `bad_request`, `context_length`, `content_filter`, `server`, `timeout`, `network`, `insufficient_credits`, `unknown`), `retryable()`, `retryAfter`, `status` |
| `RetryingClient` | Decorator: retries retryable errors with exponential backoff and full jitter, honours `Retry-After`, never retries a stream after its first event |
| `OpenRouter\OpenRouterClient` | OpenRouter Chat Completions adapter: SSE parsing (keep-alive comments, `[DONE]`, mid-stream errors, usage chunk), error mapping, timeouts and size limits |
| `OpenAI\OpenAIClient` | OpenAI API Chat Completions adapter on the same protocol code: `max_completion_tokens`, a `reasoning_effort` string (`none` when the request has tools — Chat Completions refuses function tools with reasoning on), no `temperature` when a reasoning effort is set, no OpenRouter attribution headers; the API reports no cost, so `Usage::$costUsd` is null. By model: adaptive thinking with the summary shown (`thinking: {type: adaptive, display: summarized}`) where the model has it, a disable where the model takes one, an effort the model lacks cut down, no effort for Haiku 4.5 and older. A stream asks for tool arguments as they are written (`eager_input_streaming`) and checks them: a call whose arguments do not parse is not returned and the answer ends as cut by length. A refusal carries `refusalCategory` and `refusalExplanation` and no tool calls; the tokens of thinking go to `Usage::$reasoningTokens`; the id of the request is in `ChatResponse::$requestId` and `LlmException::$requestId`. A 429 of a used-up window carries `LlmException::$resetsAt` and is not retried by `RetryingClient`. The constructor takes the name the errors are worded with (`name:`), so one class serves Anthropic, Bedrock and a gateway that speaks the Messages API |
| `Anthropic\AnthropicClient` | Anthropic Messages API adapter (`POST /v1/messages`) over the AMPHP HTTP client, not the blocking official SDK: the key in `x-api-key`, `anthropic-version: 2026-10-21`; system messages go as top-level text blocks, a cache mark becomes `cache_control`, turns with the same message role merge so the message roles alternate, tool results go in the user turn, pictures as base64 blocks (a video is a `BadRequest`); the reasoning effort goes to `output_config.effort`, the temperature is not sent (that API version refuses it); `max_tokens` defaults to 16000; thinking comes back as reasoning text and is not sent back with the history; HTTP 529 (overloaded) and an `error` stream event are retryable `Server` errors; the API reports no cost, so `Usage::$costUsd` is null |
| `AnthropicClient::bedrock()` | Claude in Amazon Bedrock: the same Messages API at `https://bedrock-mantle.{region}.api.aws/anthropic` with a Bedrock API key (bearer token) instead of SigV4 signing; model ids like `anthropic.claude-opus-5-5`; the region is checked before it becomes a host name |
| `ModelCatalog\BedrockCatalog` | `fetch(): list<ModelInfo>`: Bedrock has no models endpoint there, so the Claude models of the OpenRouter catalog in Bedrock spelling (`anthropic/claude-opus-5.5` is `anthropic.claude-opus-5-5`); access to each is decided by Bedrock |
| `Gemini\GeminiClient` | The Gemini API by a Google AI Studio key, through its OpenAI-compatible address (`https://generativelanguage.googleapis.com/v1beta/openai`): thinking as `extra_body.google.thinking_config` with the level each family takes (no thought summaries), the answer limit raised when thinking is asked for, no `temperature` for Gemini 3.6 and later, tool schemas cleaned of type lists and null branches, the thought signature of a tool call kept in `ToolCall::$signature` and sent back (a call made by another provider gets a stand-in) |
| `Gemini\VertexClient`, `Gemini\VertexAccount` | Gemini in Google Cloud (Gemini Enterprise Agent Platform, formerly Vertex AI) through its OpenAI-compatible address, with the same request rules; models are named `google/gemini-…`. `VertexAccount::fromJson()` takes the key file of a service account, signs a JWT (RS256, `ext-openssl`) and exchanges it for an hourly token without blocking the loop: the token is renewed five minutes before it expires, and concurrent callers share one exchange |
| `ModelCatalog\GeminiCatalog`, `ModelCatalog\VertexCatalog` | `fetch(): list<ModelInfo>`: the text models of a Gemini key (`GET …/openai/models`) described by the OpenRouter catalog; Vertex has no list at that address, so its catalog is the Gemini text models of the OpenRouter catalog (same spelling). Prices are the base ones: Google's higher price above 200 thousand tokens is not counted |
| `Moonshot\MoonshotClient` | Kimi models through Chat Completions: `platform()` — the Kimi Platform by a key (`https://api.moonshot.ai/v1`), `kimiCode()` — the Kimi Code subscription by a key of its console (`https://api.kimi.ai/coding/v1`). Effort as top-level `reasoning_effort`, no `temperature`, the reasoning of a turn with tool calls goes back as `reasoning_content`, the stricter tool schema of Moonshot; requests name the client as `Mercurius/<version>`. A used-up window of the subscription carries `resetsAt` from its quota |
| `ModelCatalog\KimiCodeCatalog`, `ModelCatalog\MoonshotCatalog`, `Moonshot\KimiCodeUsage` | The models of the subscription and of a platform key with their windows, media and thinking (`GET /models`; platform prices from the OpenRouter catalog); the quota of the subscription (`GET /usages`) |
| `Provider\Providers`, `Provider\Billing` | One table of provider names for every agent: a name says who is paid and for what (`openai` — the OpenAI API, `codex` — the ChatGPT subscription; `<vendor>-coding-plan` for a plan); `canonical()` turns the names of Hermes and models.dev into ours (`chatgpt` → `codex`, `ai-gateway` → `vercel`); `billing()` — metered, subscription, free with limits (NVIDIA), local or as the agent owner says |
| `Compatible\CompatibleClient`, `Compatible\Presets` | OpenAI-compatible providers as data, after the profiles of Hermes: the known addresses (another one is refused), the key setting, how the effort goes, which field carries the reasoning back, the ceiling raised where reasoning is billed against it; requests name the client as `Mercurius/<version>` |
| `ModelCatalog\CompatibleCatalog` | The models of such a provider: the window, prices and modalities its list gives, the rest from the OpenRouter catalog; non-text models are left out, an unknown model stays without a price |
| `Nvidia\ImagesClient`, `Nvidia\RetrievalClient` | The models NVIDIA hosts, besides chat (the `nvidia` preset): pictures at the address of a model (`ai.api.nvidia.com/v1/genai/<author>/<name>`, a prompt and a size of the model, one picture a request), embeddings with the required `input_type` and reranking at the address of its model. The key and the `X-BILLING-INVOKE-ORIGIN` header go only to the NVIDIA cloud |
| `ResponsesClient::xai()`, `AnthropicClient::compatible()` | Grok of xAI on the Responses API (the effort only for the Grok models that take one); MiniMax (bearer key, no streamed tool arguments) and the Tencent TokenPlan on the Messages API |
| `Antigravity\AntigravityClient` | The Chat Completions side of the `mercurius-antigravity` service (models of a Google Antigravity plan through the official CLI in a service of its own): the plain body with `reasoning.effort`, long stream timeouts; a 429 of a used-up window carries `resetsAt`, a 422 of a broken call rule is not retried |
| `ModelCatalog\AnthropicCatalog` | `fetch(): list<ModelInfo>`: the models of the key (`GET /v1/models`) described by the public OpenRouter catalog, which spells versions with dots (`claude-opus-5-5` is `anthropic/claude-opus-5.5`, a dated id is looked up without the date); models it does not know are left out. `newer: true` adds the versions the public catalog has above the newest listed one, for a server whose list is a table of its own |
| `OpenRouter\ImageClient` | `generate(ImageRequest): ImageResult`: pictures from OpenRouter image models (`POST /images`, `response_format: b64_json` — the pictures come in the response, not as links that expire); `ImageRequest` checks the count (1–10), aspect ratio and resolution tier; `ImageResult` carries `MediaPart` pictures, usage and the reported cost; no picture is an error |
| `OpenAI\ResponsesClient` | OpenAI Responses API adapter (`POST /v1/responses`), the API of the codex models and of the models that always reason, which take function tools here: system messages become `instructions`, the conversation goes as items (`message`, `function_call`, `function_call_output`), pictures as `input_image`, `store: false`, effort in `reasoning.effort` (`max` becomes `xhigh`), `max_output_tokens`; an incomplete answer is `Length` or `ContentFilter`; cached input tokens are a bucket of their own; a `response.failed` or `error` event is a classified error |
| `ModelCatalog\OpenAICatalog` | `fetch(): list<ModelInfo>`: the models of the key (`GET /v1/models`) described by the public OpenRouter catalog (`openai/<id>`); models it does not know (embeddings, speech) are left out; a model that always reasons is listed without tools. With `responses: true` — the models of the Responses API: the codex and `-pro` families stay and a model that always reasons keeps its tools |
| `ModelCatalog\OpenRouterCatalog`, `ModelInfo` | `fetch(): list<ModelInfo>` from `GET /models`: context length, prices per token, modalities, supported parameters, Artificial Analysis indices (intelligence, coding, agentic) when published, `estimateCost(Usage)` |

Notes:

- The client takes any `Amp\Http\Client\HttpClient`, so connections can go through a proxy or a custom connector; the package itself makes no network decisions.
- Errors never contain the API key or the request body; provider messages are truncated to 500 characters.
- A stream that sends no data event for `firstEventTimeout` (240 s) before the first one, or `eventTimeout` (120 s) between them, fails with a retryable `Timeout`; keep-alive comments do not count, so a provider that keeps the connection busy without answering cannot hold a call for the whole transfer timeout.
- `stream()` sends the request when iteration starts. Dropping the iterator or cancelling closes the response body.

## Development

```bash
composer install
composer check              # unit tests, PHPStan (max), Psalm (level 1)
composer test-integration   # real OpenRouter call; needs OPENROUTER_API_KEY, optional OPENROUTER_TEST_MODEL
```

Unit tests need no network: HTTP is replaced with a fake `DelegateHttpClient`.

## License

[MIT](LICENSE)
