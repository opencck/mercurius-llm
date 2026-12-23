# mercurius-llm

[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

调用大语言模型的统一接口：消息、工具、流式输出、token 和成本核算、错误与重试。适配器：OpenRouter、OpenAI API（Chat Completions 和 Responses）、Anthropic Messages API、Amazon Bedrock 中的 Claude、Gemini API 以及 Google Cloud（Vertex）中的 Gemini、Kimi Platform 和 Kimi Code 订阅、Hermes 列表中兼容 OpenAI 的提供方（DeepSeek、Z.AI、Alibaba、Groq、GMI、NVIDIA 等）、xAI、MiniMax；其他提供方以适配器的形式添加，无需改动接口。

[Mercurius](https://github.com/opencck/mercurius) 的一部分，一个自主的个人智能体。该包不依赖 Mercurius 应用，可以单独使用。

**状态：** 早期开发。

**技术栈：** PHP 8.2+、AMPHP v3（`amphp/http-client` 5）。

## 安装

在该包发布到 Packagist 之前，请从 GitHub 安装：

```bash
composer config repositories.mercurius-llm vcs https://github.com/opencck/mercurius-llm
composer require opencck/mercurius-llm:dev-master
```

## 用法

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

这些调用只会阻塞当前的 fiber：请在 Revolt 事件循环中运行它们（`Amp\async()`、AMPHP 服务器、`AsyncTestCase`）。

## 主要接口

| 类型 | 用途 |
|------|---------|
| `LlmClient` | `complete(ChatRequest, ?Cancellation): ChatResponse` 和 `stream(ChatRequest, ?Cancellation): iterable<StreamEvent>` |
| `ChatRequest` | 不可变的请求：模型、消息、工具、`maxTokens`、`temperature`、`reasoningEffort`、`extra`（合并进负载的提供方字段）；`with*()` 方法 |
| `Message`、`MessageRole` | 对话消息及消息角色：`system()`、`user()`、`assistant($text, $toolCalls)`、`toolResult($callId, $content)` |
| `ToolDefinition`、`ToolCall` | 工具描述（JSON Schema）；模型请求的调用，带原始的 `argumentsJson` 和 `arguments(): array` |
| `ChatResponse` | 文本、工具调用、`FinishReason`、`Usage`、实际使用的模型、提供方 id、推理文本 |
| `Usage` | `inputTokens`（未缓存）、`outputTokens`、`cacheReadTokens`、`cacheWriteTokens`、`reasoningTokens`（输出的一部分）、`costUsd`；`plus()`、`promptTokens()`、`totalTokens()` |
| `StreamEvent` | `TextDelta`、`ReasoningDelta`、`ToolCallDelta`，以及带有组装好的 `ChatResponse` 的最终事件 `StreamEnd` |
| `LlmException`、`ErrorKind` | 已分类的失败（`auth`、`rate_limited`、`bad_request`、`context_length`、`content_filter`、`server`、`timeout`、`network`、`insufficient_credits`、`unknown`）、`retryable()`、`retryAfter`、`status` |
| `RetryingClient` | 装饰器：以带完全抖动的指数退避重试可重试的错误，遵循 `Retry-After`，流在第一个事件之后绝不重试 |
| `OpenRouter\OpenRouterClient` | OpenRouter Chat Completions 适配器：SSE 解析（keep-alive 注释、`[DONE]`、流中途错误、usage 块）、错误映射、超时和大小限制 |
| `OpenAI\OpenAIClient` | 基于同一套协议代码的 OpenAI API Chat Completions 适配器：`max_completion_tokens`、字符串形式的 `reasoning_effort`（请求带工具时为 `none`——Chat Completions 在开启推理时拒绝函数工具）、设置了思考强度时不带 `temperature`、不带 OpenRouter 的归属请求头；该 API 不报告成本，所以 `Usage::$costUsd` 为 null。按模型区分：模型支持时使用带摘要显示的自适应思考（`thinking: {type: adaptive, display: summarized}`），模型接受时发送关闭思考，模型没有的努力等级会被下调，Haiku 4.5 及更早的模型不发送努力等级。流式请求要求工具参数边写边传（`eager_input_streaming`）并加以检查：参数无法解析的调用不会返回，应答以“按长度截断”结束。拒绝会带上 `refusalCategory` 和 `refusalExplanation`，且不带工具调用；思考所用的令牌计入 `Usage::$reasoningTokens`；请求标识在 `ChatResponse::$requestId` 和 `LlmException::$requestId` 中。窗口用尽的 429 带有 `LlmException::$resetsAt`，`RetryingClient` 不会重试它。构造函数接受用于错误措辞的名称（`name:`），因此同一个类可服务于 Anthropic、Bedrock 以及使用 Messages API 的网关 |
| `Anthropic\AnthropicClient` | 基于 AMPHP HTTP 客户端（而非会阻塞的官方 SDK）的 Anthropic Messages API 适配器（`POST /v1/messages`）：密钥放在 `x-api-key`，`anthropic-version: 2026-10-21`；系统消息作为顶层文本块发送，缓存标记变为 `cache_control`，消息角色相同的轮次会被合并以使消息角色交替，工具结果放在 user 轮次中，图片为 base64 块（视频会得到 `BadRequest`）；思考强度进入 `output_config.effort`，不发送 temperature（该 API 版本会拒绝它）；`max_tokens` 默认为 16000；思考内容作为推理文本返回，且不会随历史一起回传；HTTP 529（过载）和流中的 `error` 事件是可重试的 `Server` 错误；该 API 不报告成本，所以 `Usage::$costUsd` 为 null |
| `AnthropicClient::bedrock()` | Amazon Bedrock 中的 Claude：同一套 Messages API，位于 `https://bedrock-mantle.{region}.api.aws/anthropic`，使用 Bedrock API 密钥（bearer 令牌）而非 SigV4 签名；模型 id 形如 `anthropic.claude-opus-5-5`；区域在成为主机名之前会经过检查 |
| `ModelCatalog\BedrockCatalog` | `fetch(): list<ModelInfo>`：Bedrock 在那里没有模型端点，所以取 OpenRouter 目录中的 Claude 模型，并改写为 Bedrock 的拼写（`anthropic/claude-opus-5.5` 即 `anthropic.claude-opus-5-5`）；每个模型能否访问由 Bedrock 决定 |
| `Gemini\GeminiClient` | 使用 Google AI Studio 密钥的 Gemini API，经由其兼容 OpenAI 的地址（`https://generativelanguage.googleapis.com/v1beta/openai`）：思考通过 `extra_body.google.thinking_config` 传递，级别按各模型系列所接受的取值（不请求思考摘要）；请求思考时提高回答上限；对 Gemini 3.6 及更新的模型不发送 `temperature`；工具 schema 会清除类型列表和 null 分支；工具调用的思考签名保存在 `ToolCall::$signature` 中并随请求发回（由其他提供方发起的调用使用占位值） |
| `Gemini\VertexClient`、`Gemini\VertexAccount` | Google Cloud 中的 Gemini（Gemini Enterprise Agent Platform，原 Vertex AI），经由其兼容 OpenAI 的地址，请求规则相同；模型名形如 `google/gemini-…`。`VertexAccount::fromJson()` 接收服务账号的密钥文件，签发 JWT（RS256，`ext-openssl`）并换取有效期一小时的令牌，不阻塞事件循环：令牌在过期前五分钟刷新，并发调用共用一次交换 |
| `ModelCatalog\GeminiCatalog`、`ModelCatalog\VertexCatalog` | `fetch(): list<ModelInfo>`：Gemini 密钥可用的文本模型（`GET …/openai/models`），由 OpenRouter 目录描述；Vertex 在该地址没有模型列表，因此其目录取 OpenRouter 目录中的 Gemini 文本模型（拼写相同）。价格为基础价：Google 对超过 20 万 token 的请求的更高价格未计入 |
| `Moonshot\MoonshotClient` | 经由 Chat Completions 调用 Kimi 模型：`platform()` 为使用密钥的 Kimi Platform（`https://api.moonshot.ai/v1`），`kimiCode()` 为使用其控制台密钥的 Kimi Code 订阅（`https://api.kimi.ai/coding/v1`）。思考强度通过顶层 `reasoning_effort` 设置，不发送 `temperature`，带工具调用的回合的推理以 `reasoning_content` 字段回传，工具 schema 遵循 Moonshot 更严格的规则；请求以 `Mercurius/<版本>` 标明客户端。订阅额度窗口用尽时，错误带有从额度查询得到的 `resetsAt` |
| `ModelCatalog\KimiCodeCatalog`、`ModelCatalog\MoonshotCatalog`、`Moonshot\KimiCodeUsage` | 订阅和平台密钥可用的模型，含上下文窗口、媒体与思考能力（`GET /models`；平台价格取自 OpenRouter 目录）；订阅额度（`GET /usages`） |
| `Provider\Providers`、`Provider\Billing` | 所有智能体共用的提供方名称表：名称表明向谁付费、为什么付费（`openai` — OpenAI API，`codex` — ChatGPT 订阅；供应商的套餐为 `<供应商>-coding-plan`）；`canonical()` 把 Hermes 和 models.dev 的名称转换为我们的名称（`chatgpt` → `codex`，`ai-gateway` → `vercel`）；`billing()` — 按 token 计费、订阅、免费但有限额（NVIDIA）、本地或由智能体所有者决定 |
| `Compatible\CompatibleClient`、`Compatible\Presets` | 按 Hermes 的配置以数据形式描述的兼容 OpenAI 的提供方：已知地址（其他地址被拒绝）、密钥设置、思考强度的格式、回传推理内容的字段、在推理计入上限的模型上提高回答上限；请求以 `Mercurius/<版本>` 标明客户端 |
| `ModelCatalog\CompatibleCatalog` | 此类提供方的模型：上下文窗口、价格和模态取自其列表，其余取自 OpenRouter 目录；非文本模型不收录，未知模型保留但无价格 |
| `Nvidia\ImagesClient`、`Nvidia\RetrievalClient` | NVIDIA 托管的模型（聊天之外，聊天走 `nvidia` 预设）：按模型地址生成图片（`ai.api.nvidia.com/v1/genai/<作者>/<名称>`，提示词和模型支持的尺寸，每次请求一张图）、带必填 `input_type` 的嵌入，以及按模型地址的重排序。密钥和 `X-BILLING-INVOKE-ORIGIN` 请求头只发往 NVIDIA 云 |
| `ResponsesClient::xai()`、`AnthropicClient::compatible()` | xAI 的 Grok（Responses API，仅对支持的 Grok 模型发送思考强度）；MiniMax（bearer 密钥，不流式传输工具参数）和腾讯 TokenPlan（Messages API） |
| `Antigravity\AntigravityClient` | `mercurius-antigravity` 服务的 Chat Completions 客户端（通过独立服务中的官方 CLI 使用 Google Antigravity 套餐的模型）：使用带 `reasoning.effort` 的普通请求体和较长的流超时；窗口用尽的 429 带有 `resetsAt`，违反调用规则的 422 不会重试 |
| `ModelCatalog\AnthropicCatalog` | `fetch(): list<ModelInfo>`：该密钥可用的模型（`GET /v1/models`），由公开的 OpenRouter 目录进行描述，该目录用点号书写版本（`claude-opus-5-5` 即 `anthropic/claude-opus-5.5`，带日期的 id 查找时去掉日期）；它不认识的模型会被略去。`newer: true` 会加入公开目录中比列表里最新版本更新的版本，用于列表是自带表格的服务器 |
| `OpenRouter\ImageClient` | `generate(ImageRequest): ImageResult`：来自 OpenRouter 图像模型的图片（`POST /images`，`response_format: b64_json`——图片随响应返回，而不是会过期的链接）；`ImageRequest` 检查数量（1–10）、宽高比和分辨率档位；`ImageResult` 携带 `MediaPart` 图片、usage 和报告的成本；没有图片即为错误 |
| `OpenAI\ResponsesClient` | OpenAI Responses API 适配器（`POST /v1/responses`），这是 codex 模型和始终进行推理的模型所用的 API，这些模型在此处接受函数工具：系统消息变为 `instructions`，对话以条目（`message`、`function_call`、`function_call_output`）形式发送，图片为 `input_image`，`store: false`，强度放在 `reasoning.effort`（`max` 变为 `xhigh`），`max_output_tokens`；不完整的回答为 `Length` 或 `ContentFilter`；缓存的输入 token 单独成一档；`response.failed` 或 `error` 事件是已分类的错误 |
| `ModelCatalog\OpenAICatalog` | `fetch(): list<ModelInfo>`：该密钥可用的模型（`GET /v1/models`），由公开的 OpenRouter 目录描述（`openai/<id>`）；它不认识的模型（嵌入、语音）会被略去；始终进行推理的模型列出时不带工具。使用 `responses: true` 时——Responses API 的模型：保留 codex 和 `-pro` 系列，始终进行推理的模型保留其工具 |
| `ModelCatalog\OpenRouterCatalog`、`ModelInfo` | 来自 `GET /models` 的 `fetch(): list<ModelInfo>`：上下文长度、每 token 的价格、模态、支持的参数、已发布时的 Artificial Analysis 指数（intelligence、coding、agentic）、`estimateCost(Usage)` |

说明：

- 客户端接受任意 `Amp\Http\Client\HttpClient`，因此连接可以经过代理或自定义连接器；该包本身不做任何网络方面的决定。
- 错误中绝不包含 API 密钥或请求体；提供方的消息会被截断到 500 个字符。
- 在第一个数据事件之前超过 `firstEventTimeout`（240 秒）、或事件之间超过 `eventTimeout`（120 秒）没有发送任何数据事件的流，会以可重试的 `Timeout` 失败；keep-alive 注释不计入，因此一个让连接保持忙碌却不作答的提供方，无法让一次调用占满整个传输超时。
- `stream()` 在迭代开始时才发送请求。丢弃迭代器或取消会关闭响应体。

## 开发

```bash
composer install
composer check              # unit tests, PHPStan (max), Psalm (level 1)
composer test-integration   # real OpenRouter call; needs OPENROUTER_API_KEY, optional OPENROUTER_TEST_MODEL
```

单元测试不需要网络：HTTP 被伪造的 `DelegateHttpClient` 取代。

## 许可证

[MIT](LICENSE)
