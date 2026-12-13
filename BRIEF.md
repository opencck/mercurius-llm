# BRIEF — mercurius-llm

Единый асинхронный интерфейс вызова больших языковых моделей на AMPHP v3: сообщения, инструменты, потоковый ответ,
учёт токенов и стоимости, классифицированные ошибки и повторы. Адаптеры: OpenRouter, OpenAI (Chat Completions и
Responses API), Anthropic Messages API, Claude в Amazon Bedrock, Gemini API и Gemini в Google Cloud (Vertex), Kimi,
совместимые с Chat Completions провайдеры по профилям Hermes (DeepSeek, Z.AI, Alibaba, Groq и др.), xAI, MiniMax;
таблица имён провайдеров и способов оплаты; каталоги моделей этих провайдеров; генерация картинок
через OpenRouter. Компонент — часть Меркуриуса (`opencck/mercurius`), подключается сабмодулем в `packages/llm/` и не зависит
от приложения: годится любому PHP-приложению на цикле событий Revolt.

## Назначение и границы

В компоненте:

- интерфейс `LlmClient` и неизменяемые типы запроса, ответа, сообщений, инструментов, событий потока и расхода;
- адаптеры провайдеров: тело запроса, разбор ответа и потока, классификация ошибок, таймауты и пределы размера;
- декоратор повторов `RetryingClient`;
- чтение каталогов моделей (контекст, цены, модальности, параметры, индексы) и оценка стоимости по ценам каталога;
- клиент картинок OpenRouter.

В приложении остаётся:

- выбор сети: компонент принимает любой `Amp\Http\Client\HttpClient`, а VLESS или прокси подставляет приложение
  (компонент `connectors`);
- ссылки моделей с приставкой провайдера (`openrouter:`, `openai:`, `anthropic:`, `gemini:` и т. д.), профили
  провайдеров, роли моделей, выбор по профилю части, каскад, бюджет запуска;
- запись расхода (`llm_calls`), хранение каталога (`model_catalog`), трассы;
- провайдер `codex:` (подписка ChatGPT): `CodexClient`, `CodexCatalog`, `CodexSubscription` лежат в
  `src/Infrastructure/Llm/ChatGpt/` приложения, потому что им нужны хранилище секретов и вход владельца агента.

## Как устроено

| Класс / каталог | Что делает |
|-----------------|------------|
| `LlmClient` | `complete(ChatRequest, ?Cancellation): ChatResponse` и `stream(...)`: события потока `StreamEvent` |
| `ChatRequest` | Неизменяемый запрос: модель, сообщения, инструменты, `maxTokens`, `temperature`, `reasoningEffort`, `extra`; методы `with*()` |
| `Message`, `MessageRole`, `MediaPart` | Сообщение и роль сообщения (`system()`, `user()` с картинками и видео, `assistant()`, `toolResult()`, метка кеша `cached()`); вложение `image()`/`video()` с `dataUrl()` |
| `ToolDefinition`, `ToolCall` | Инструмент с JSON Schema; вызов модели с исходной строкой аргументов, `arguments()` и подписью провайдера `signature` |
| `ChatResponse`, `FinishReason` | Текст, вызовы инструментов, причина завершения, `Usage`, фактическая модель, id у провайдера, рассуждение; `toMessage()` |
| `Usage` | Токены по корзинам (вход без кеша, выход, чтение и запись кеша, рассуждение) и `costUsd`; `plus()`, `totalTokens()` |
| `StreamEvent`: `TextDelta`, `ReasoningDelta`, `ToolCallDelta`, `StreamEnd` | События потока; `StreamEnd` несёт собранный `ChatResponse` |
| `LlmException`, `ErrorKind` | Ошибка с видом (`auth`, `rate_limited`, `bad_request`, `context_length`, `content_filter`, `server`, `timeout`, `network`, `insufficient_credits`, `unknown`), `retryable()`, `retryAfter`, `status` |
| `RetryingClient` | Декоратор: 3 попытки, экспоненциальная задержка с полным джиттером (1–30 с), `Retry-After` до 60 с, поток не повторяется после первого события; `onRetry` для журнала |
| `ImageRequest`, `ImageResult` | Запрос картинок (число 1–10, соотношение сторон, разрешение) и результат: картинки `MediaPart`, `Usage`, модель |
| `OpenRouter/OpenRouterClient` | Адаптер OpenRouter Chat Completions; заголовки атрибуции `X-Title` и `HTTP-Referer` |
| `OpenRouter/ChatCompletions`, `Dialect` | Общий протокол Chat Completions для OpenRouter, OpenAI и совместимого адреса Google; диалект задаёт отличия тела запроса (`@internal`) |
| `OpenRouter/HttpTransport` | Запрос с ключом или с токеном от источника-замыкания, таймауты соединения, тишины и передачи, предел тела ответа, разбор JSON (`@internal`) |
| `OpenRouter/SseParser`, `EventStream`, `StreamAccumulator` | Разбор SSE (keep-alive, `[DONE]`, предел события 4 МБ), таймауты первого и следующих событий, сборка ответа из дельт |
| `OpenRouter/PayloadMapper`, `ErrorClassifier`, `Json` | Тело запроса и разбор ответа; классификация HTTP-статусов и ошибок потока; безопасное чтение полей JSON |
| `OpenRouter/ImageClient` | `generate(ImageRequest)`: `POST /images` с `b64_json` |
| `OpenAI/OpenAIClient` | Адаптер OpenAI Chat Completions на общем коде (`Dialect::OpenAI`) |
| `OpenAI/ResponsesClient`, `ResponsesMapper`, `ResponsesAccumulator` | Адаптер OpenAI Responses API (`POST /v1/responses`, `store: false`) для моделей codex, `-pro` и моделей, которые рассуждают всегда |
| `Anthropic/AnthropicClient`, `MessagesMapper`, `MessagesAccumulator` | Адаптер Anthropic Messages API; `AnthropicClient::bedrock()` — тот же API в Bedrock с ключом-токеном и проверкой региона |
| `Antigravity/AntigravityClient` | Клиент сервиса `mercurius-antigravity` на общем Chat Completions |
| `Gemini/GeminiClient`, `VertexClient` | Адаптеры Gemini API (ключ AI Studio) и Gemini в Google Cloud (сервисный аккаунт) на общем коде (`Dialect::Gemini`) |
| `Gemini/VertexAccount` | Сервисный аккаунт: JWT RS256, обмен на часовой токен, кеш, один обмен на всех ожидающих |
| `Gemini/GeminiModel`, `ToolSchema` | Правила семейств Gemini (мышление, `temperature`, предел ответа, заглушка подписи) и очистка схем инструментов (`@internal`) |
| `ModelCatalog/OpenRouterCatalog`, `ModelInfo` | `GET /models` → `ModelInfo` (контекст, цены, модальности, параметры, индексы, `estimateCost()`); `toolReliable()` — модели с надёжным вызовом инструментов |
| `Provider/Providers`, `Billing` | Таблица имён провайдеров, псевдонимы Hermes и models.dev, занятые слова, способ оплаты ([Имена провайдеров](#имена-провайдеров)) |
| `ClientIdentity`, `Effort` | Как агент называет себя провайдеру; лестница усилий и `clamp()` по Hermes |
| `Compatible/Preset`, `Wire`, `Presets`, `CompatibleClient` | Совместимые с Chat Completions провайдеры как данные и их клиент ([Совместимые провайдеры](#совместимые-провайдеры)) |
| `ModelCatalog/CompatibleCatalog` | Модели совместимого провайдера: что даёт его список, остальное — по каталогу OpenRouter |
| `ModelCatalog/OpenAICatalog`, `AnthropicCatalog`, `BedrockCatalog`, `GeminiCatalog`, `VertexCatalog` | Модели ключа провайдера, описанные записями открытого каталога OpenRouter; у Bedrock — модели Claude из каталога OpenRouter в написании Bedrock, у Vertex — текстовые модели Gemini оттуда же |

## Решения

- **Один интерфейс на все API.** Ядро Меркуриуса знает только `LlmClient`; новый провайдер — новый адаптер без правки
  ядра (обязательная абстракция модели).
- **Ошибки типизированы по виду, а не по провайдеру.** Повтор, каскад и запасная модель решаются по `ErrorKind`
  одинаково для всех адаптеров.
- **Повторы — отдельным декоратором.** Адаптеры не повторяют сами; `RetryingClient` можно настроить или не ставить.
- **Поток не повторяется после первого события:** вызывающий уже показал часть ответа, повтор её бы задвоил.
- **Таймауты потока по событиям с данными** (240 с до первого, 120 с между ними), keep-alive не в счёт: молчащий
  провайдер не держит вызов до таймаута передачи.
- **Пределы размера** у тела ответа (32 МБ), события SSE (4 МБ) и тела ошибки (64 КБ): ответ провайдера — недоверенные данные.
- **Секреты не утекают:** ключ — `#[\SensitiveParameter]`, в ошибках нет ключа и тела запроса, сообщение провайдера
  обрезается до 500 символов.
- **Сеть выбирает вызывающий:** клиент принимает любой `HttpClient`, поэтому VLESS и прокси не нужны компоненту.
- **Anthropic — на HTTP-клиенте AMPHP, а не на официальном SDK:** SDK блокирует цикл событий.
- **Рассуждение и усилие Messages API — по модели.** Адаптивное рассуждение шлётся с показом сводки (у новых
  моделей текст рассуждения по умолчанию скрыт) и только там, где его просили или где оно включено у модели само;
  `none` — отключение там, где модель его принимает, иначе наименьшее усилие; уровень, которого у модели нет,
  срезается вниз (`xhigh` → `high` на 4.6), а не поднимается до `max`, как в hermes: вызывающий не просил дороже.
- **Потоковые аргументы инструментов проверяет компонент.** С `eager_input_streaming` API их не проверяет; вызов с
  неразбираемыми аргументами не возвращается на исполнение, ответ кончается причиной «длина». Для Bedrock поле не
  шлётся: старые развёртывания его отвергают.
- **Отказ модели — не вызов.** Вызов инструмента, оборванный отказом, не отдаётся; причина отказа — в `ChatResponse`.
- **Имя провайдера в ошибке не стирает `resetsAt` и `requestId`:** переименованное исключение несёт их дальше.
- **Исчерпанное окно лимита не повторяется.** 429 с временем открытия окна (`error.resets_at` в теле или заголовок
  сброса при статусе окна `rejected`) несёт `resetsAt`; ждать часами — решение вызывающего, а не цикла повторов.
  Заголовок сброса без `rejected` — обычное притормаживание и повторяется как раньше.
- **Gemini и Vertex — через совместимый адрес Google,** одним диалектом; подробности — [Gemini и Vertex](#gemini-и-vertex).
- **Bedrock — по ключу Bedrock API, без SigV4:** подпись требует AWS SDK; регион проверяется по форме до того, как стать
  именем хоста.
- **Каталоги прямых провайдеров описываются каталогом OpenRouter:** без цен и признаков модель нельзя выбрать по
  профилю, поэтому модели без записи там не попадают в каталог.
- **Стоимость — только от провайдера:** OpenAI и Anthropic её не сообщают, `costUsd` — null, оценку делает
  приложение по `ModelInfo::estimateCost()`.
- **Отличия от hermes отмечены ссылками `ref:`** в коде (слияние ролей сообщений Anthropic, классификатор ошибок, метки кеша,
  Responses API).

## Gemini и Vertex

Оба провайдера Google ходят на адрес, совместимый с Chat Completions, и делят диалект `Dialect::Gemini`. Родного
клиента (`generateContent`, Interactions) в компоненте нет: hermes ходит им по умолчанию, здесь выбран совместимый адрес,
чтобы работали общий разбор потока и классификация ошибок. Проверено на подставных ответах по документации Google и
коду hermes. Ключом вживую проверено 2026-12-05 (Gemini API): список моделей, ответ, петля из трёх инструментов на
`gemini-flash-latest` и `gemini-3.5-flash` — подписи мышления возвращаются и принимаются.

- **Адреса.** Gemini API — `https://generativelanguage.googleapis.com/v1beta/openai`, ключ в `Authorization: Bearer`.
  Vertex — `https://{хост}/v1beta1/projects/{проект}/locations/{регион}/endpoints/openapi`; хост без приставки у
  региона `global`. Проект и регион проверяются по форме до того, как стать частью адреса.
- **Вход Vertex.** `VertexAccount` разбирает JSON сервисного аккаунта, подписывает JWT (RS256, OpenSSL) и меняет его
  на токен в `https://oauth2.googleapis.com/token` (область `cloud-platform`). Адрес обмена из JSON не берётся: он
  задаётся кодом. Токен обновляется за пять минут до истечения; обмен один на всех ожидающих и не зависит от отмены
  вызвавшего. Ключ, подписанный JWT и токен в исключения не попадают; очередь ошибок OpenSSL сбрасывается непрочитанной.
  Учётные данные по умолчанию (ADC) не читаются.
- **Расход мышления.** Совместимый адрес считает мысли только в `total_tokens`: `completion_tokens` — видимый ответ
  (2026-12-05: 2 из 8081 при уровне `high`). Разница `total_tokens − prompt_tokens − completion_tokens` при пустом
  `reasoning_tokens` прибавляется к выходу и показывается как мышление (`PayloadMapper::usage`), как у hermes в
  родном адаптере. Иначе расход и цена занижены в разы.
- **Подписи мышления.** Gemini 3 и новее подписывает вызов инструмента (`extra_content.google.thought_signature`) и
  без подписи в следующем запросе отвечает 400. Подпись хранится в `ToolCall::$signature`, читается из ответа и из
  потока и возвращается только в диалекте Gemini. Пустая подпись — не подпись. Вызов без подписи (сделан другим
  провайдером) получает заглушку `skip_thought_signature_validator` — на первом вызове шага и только у моделей,
  которые подписи проверяют. Хранить подпись вместе с историей — дело приложения.
- **Мышление.** `reasoningEffort` переводится в `extra_body.google.thinking_config` по семейству: Gemini 2.5 —
  только отключение бюджетом 0; Gemini 3 Pro — `low` и `high`; остальные модели с уровнями — `low`/`medium`/`high`;
  `xhigh` — только моделям, которые его принимают; Gemini 4 не отключается (наименьший уровень). Моделям не-Gemini
  на том же ключе поле не шлётся. Сводки мыслей не запрашиваются (`include_thoughts: false`): как совместимый адрес
  их отдаёт, не проверено, а текст ответа они испортить не должны.
- **Предел ответа и `temperature`.** Мышление расходует предел ответа: когда оно запрошено, предел поднимается до
  65 535. При отключённом мышлении малый предел сохраняется. `temperature` не шлётся моделям 3.6 и новее.
- **Схемы инструментов.** `type` списком и ветвь `null` в объединении адрес отвергает; первое становится одним типом
  с `nullable` или `anyOf`, второе — оставшейся схемой с `nullable`.
- **Ошибки.** Тело ошибки бывает обёрнуто в список. «You exceeded your current quota» с признаком окна (время
  повтора, «per minute», бесплатный уровень) — `rate_limited`, а не «кончились деньги»; время из «retry in N s»
  становится `retryAfter`. Причины завершения приходят заглавными; `SAFETY`, `RECITATION` и подобные — `content_filter`.
- **Цена.** API стоимость не сообщает. Каталог даёт базовую цену; повышенная цена Google для запросов длиннее
  200 тысяч токенов не учитывается — известная неточность оценки.

## Moonshot и Kimi Code

`Moonshot/MoonshotClient` — модели Kimi через Chat Completions с диалектом `Dialect::Moonshot`: Kimi Platform за
токен (`platform()`, `https://api.moonshot.ai/v1` или `https://api.moonshot.cn/v1`) и подписка Kimi Code
(`kimiCode()`, `https://api.kimi.ai/coding/v1` или `https://api.kimi.com/coding/v1`). Другие адреса не принимаются:
ключ ушёл бы туда. Проверено на подставных ответах по документации Kimi, коду официального клиента
(`references/kimi-code`) и hermes; ключами вживую не проверялось.

- **Заголовки.** `User-Agent: Mercurius/<версия>` (версия — только буквы, цифры и `._+-`, иначе `dev`),
  `HTTP-Referer: https://mercurius.opencck.org`, `X-Title: Mercurius`. Заголовков устройства официального клиента
  (`X-Msh-*`) нет: правила Kimi Code запрещают подменять идентификатор клиента.
- **Мышление.** `MoonshotModel::thinking()`: K3, K3.1 и `kimi-for-coding` — верхнее `reasoning_effort` `low`/`high`/
  `max` (`medium` → `high`, `xhigh` → `max`); `none` не шлётся — выключить мышление нельзя, модель думает со своим
  уровнем. `kimi-for-coding-highspeed` — без уровня. K2 платформы — `thinking: {type: enabled, keep: all}`. Форма
  официального клиента (`thinking.effort`) не используется: документация обеих сторон называет верхнее поле.
- **Предел ответа и `temperature`.** Ответ ограничивается `max_completion_tokens` не меньше 32 000: мышление
  расходует предел. `temperature` не шлётся.
- **Рассуждение в истории.** `Message::$reasoning` — рассуждение хода ассистента. В диалекте Moonshot оно уходит
  полем `reasoning_content`; ход с вызовами без рассуждения получает пробел (иначе 400), пустой текст рядом с
  вызовами не шлётся. Другим диалектам поле не уходит. Из ответа и из потока рассуждение читается и под именем
  `reasoning_content`.
- **Схемы инструментов.** `Moonshot/ToolSchema`: локальные `$ref` раскрываются, у каждого узла есть тип, ветви
  `null` и `nullable` убираются, перечисления скаляров без `null` и `""`, у объектов — `required` из своих свойств.
- **Поток.** Kimi шлёт новый `id` с каждым куском аргументов вызова: имя вызова — первый `id` (для всех диалектов;
  остальные шлют его один раз). Usage — и вверху кадра, и в `choices[0]`; чтение из кеша — `cached_tokens` вверху
  `usage`, если его нет в `prompt_tokens_details`.
- **Ошибки.** Общий классификатор знает тексты Kimi: тело больше 2 МБ, предел токенов модели и «Input token length too
  long» — `context_length`; «considered high risk» — `content_filter`; кончившийся баланс, квота токенов, «Extra
  Usage» — `insufficient_credits`; 403 «subscription does not have access to» и «plan supports only» — модель вне
  плана, `bad_request`; идентификатор запроса — заголовок `x-trace-id`.
- **Окна подписки.** 429 исчерпанного окна («usage limit» — 5 часов, неделя, месяц; кончившийся «Extra Usage»)
  у `kimiCode()` получает `resetsAt`: позднейший сброс исчерпанных окон из квоты `Moonshot/KimiCodeUsage`
  (`GET /usages`), без ответа — через час. С `resetsAt` ошибка не повторяется.
- **Каталоги.** `ModelCatalog\KimiCodeCatalog` — модели подписки из `/models` (окно `limit.context`, медиа,
  `reasoning.type`, `supports_tool_use`), цены 0. `ModelCatalog\MoonshotCatalog` — модели платформы из `/models`
  (окно, медиа, мышление), цены и индексы — из записей `moonshotai/<id>` каталога OpenRouter; без записи — без цены.
- **Цена.** API стоимость не сообщает: `Usage::$costUsd` — null.

## Имена провайдеров

`Provider/Providers` — одна таблица имён провайдеров моделей для всех, кто берёт компонент (решения владельца
2026-11-30). Имя называет, кому и за что платят, а не протокол и не способ входа:

- оплата за токен по ключу — имя поставщика, как у Hermes и models.dev: `deepseek`, `xai`, `zai`, `alibaba`, `minimax`;
- подписка или план — имя товара: `codex` (подписка ChatGPT; `openai` — ключ OpenAI API), `claude`, `kimi`, `grok`,
  `qwen`, `copilot`; план поставщика — `<поставщик>-coding-plan`, как в models.dev;
- регион — не провайдер: имён с `-cn` нет, адрес выбирается настройкой; региональные имена Hermes (`minimax-cn`,
  `kimi-coding-cn`) названы в `regional()`;
- имена Hermes и models.dev — псевдонимы (`canonical()`: `chatgpt` → `codex`, `xai-oauth` → `grok`, `ai-gateway` →
  `vercel`), регистр и подчёркивание вместо дефиса не важны. Псевдонима нет, где слово у нас значит другое: `grok`
  и `qwen` у Hermes — ключ провайдера, здесь — подписки;
- служебные слова других агентов (`custom`, `local`, `auto`, `main`, `moa`) заняты и провайдерами не становятся;
  `takenWords()` — всё занятое, чтобы свой адрес владельца агента или MCP не взяли чужое имя.

`Billing` — способ оплаты у каждого имени: `metered` (каждый вызов стоит денег), `subscription` (вызов 0 $, но окна и
квоты), `free` (вызов 0 $, предел — частота запросов и условия провайдера: NVIDIA), `local` (своё железо), `owner` (как скажет
владелец агента: свой адрес, MCP; вне таблицы — оно).

## Идентификатор клиента

`ClientIdentity` — как агент называет себя провайдеру: `User-Agent: Mercurius/<версия>` (версия — только буквы,
цифры и `._+-`, иначе `dev`), `HTTP-Referer: https://mercurius.opencck.org`, `X-Title: Mercurius`. Правило
владельца агента (2026-11-30): где Hermes называет себя, называем себя мы; где Hermes берёт идентификатор другого клиента —
берётся тот же (это касается входов OAuth). Настройкой заголовки не меняются.

## Совместимые провайдеры

Провайдеры, говорящие на Chat Completions OpenAI, — данными: `Compatible/Preset` (имя, переменная ключа, известные
адреса и переменная выбора адреса, образец хоста, путь списка моделей или статический список, автор для каталога
OpenRouter) и `Compatible/Wire` (отличия тела). `Compatible/Presets` — набор по профилям Hermes; `CompatibleClient`
— клиент на общем `ChatCompletions` с `Dialect::Compatible`. Проверено на подставных ответах; вживую 2026-11-30 — ключами Groq,
GMI и Alibaba: поток, вызов инструмента со вложенной схемой, возврат рассуждения и ответ — Groq (`gpt-oss-120b`), Alibaba
(`qwen4-max`, `kimi-k3.1-pro`, `deepseek-v4.1-flash`, чтение из кеша); GMI при нулевом балансе — 402 `insufficient_credits`.

| Провайдер | Адрес по умолчанию | Ключ | Что своё |
|---|---|---|---|
| `vercel` | `ai-gateway.vercel.sh/v1` | `AI_GATEWAY_API_KEY` | `reasoning: {effort}`, без усилия — `medium` |
| `kilocode` | `api.kilo.ai/api/gateway` | `KILOCODE_API_KEY` | `reasoning: {effort}` |
| `nous` | `inference-api.nousresearch.com/v1` | `NOUS_API_KEY` | `reasoning: {effort}`, без усилия — `medium`; ключ платит кредитами портала, не подпиской |
| `nvidia` | `integrate.api.nvidia.com/v1` | `NVIDIA_API_KEY` | по семейству модели — [NVIDIA NIM](#nvidia-nim) |
| `gmi` | `api.gmi-serving.com/v1` | `GMI_API_KEY` | список с окнами и ценами |
| `upstage` | `api.upstage.ai/v1` | `UPSTAGE_API_KEY` | без усилия — `medium`, Solar Mini — без |
| `arcee` | `api.arcee.ai/api/v1` | `ARCEEAI_API_KEY` | — |
| `xiaomi` | `api.xiaomimimo.com/v1` | `XIAOMI_API_KEY` | список отказывает верному ключу — статический; рассуждение обязательно назад |
| `nebius` | `api.tokenfactory.nebius.com/v1` | `NEBIUS_API_KEY` | список `?verbose=true`; усилие только семействам с рассуждением |
| `huggingface` | `router.huggingface.co/v1` | `HF_TOKEN` | — |
| `ollama-cloud` | `ollama.com/v1` | `OLLAMA_API_KEY` | `none` выключает, `xhigh` → `max` |
| `tencent-tokenhub` | `tokenhub.tencentmaas.com/v1` | `TOKENHUB_API_KEY` | без усилия — `high`; статический список |
| `deepinfra`, `fireworks` | `api.deepinfra.com/v1/openai`, `api.fireworks.ai/inference/v1` | `DEEPINFRA_API_KEY`, `FIREWORKS_API_KEY` | `none` выключает |
| `novita` | `api.novita.ai/openai/v1` | `NOVITA_API_KEY` | — |
| `groq` | `api.groq.com/openai/v1` | `GROQ_API_KEY` | GPT-OSS — `low`/`medium`/`high` (вживую 2026-11-30: `default` — 400), прочие — только `default`; рассуждение назад не уходит (строгая схема) |
| `deepseek` | `api.deepseek.com/v1` | `DEEPSEEK_API_KEY` | `thinking` всегда; рассуждение обязательно назад |
| `zai`, `zai-coding-plan` | `api.z.ai/api/paas/v4`, `…/api/coding/paas/v4` | `ZAI_API_KEY`, `ZAI_CODING_PLAN_API_KEY` | `thinking` с GLM-4.5, `reasoning_effort` у GLM-5.2 и 5.3 |
| `alibaba`, `alibaba-coding-plan`, `alibaba-token-plan` | `dashscope-intl.aliyuncs.com/compatible-mode/v1` и др. | `DASHSCOPE_API_KEY`, `ALIBABA_CODING_PLAN_API_KEY`, `ALIBABA_TOKEN_PLAN_API_KEY` | `preserve_thinking` для Qwen 3.6+; адрес рабочего пространства `ws-*.<регион>.maas.aliyuncs.com` |
| `stepfun-plan` | `api.stepfun.ai/step_plan/v1` | `STEPFUN_API_KEY` | — |

- **Адрес.** Только из списка пресета или, у Alibaba, по образцу хоста рабочего пространства (`https`, без
  пользователя, порта, запроса); иначе отказ: ключ ушёл бы туда. Адрес по умолчанию — первый.
- **Усилие.** `Effort::clamp()` — по `clamp_effort` Hermes: уровень поставщика как есть, иначе ближайший слабее,
  иначе самый слабый; `none` не становится целью включённого запроса. Провайдер без известной формы усилия его не
  получает.
- **Рассуждение назад** (`Wire::$carrier`): `none` — не уходит; `content` — `reasoning_content`, когда есть;
  `padded` — ход с вызовами без рассуждения получает пробел (DeepSeek, Xiaomi), как у Kimi.
- **Потолок ответа.** `max_tokens`; у моделей, где рассуждение входит в потолок (DeepSeek, Alibaba — проверено
  вживую 2026-11-30: при потолке 20 весь ответ ушёл в рассуждение), он поднимается до 16 000, если не выключено
  рассуждение.
- **Цена.** API стоимость не сообщает: `Usage::$costUsd` — null.

### Каталог совместимого провайдера

`ModelCatalog/CompatibleCatalog` — модели списка (`GET /models` или статический список пресета). Что даёт список —
окно (`context_length`, `context_window`), потолок ответа, цены за токен (`pricing.prompt`, `completion`, чтение и
запись кеша), модальности — берётся из него (так у Groq и GMI); остальное — из открытого каталога OpenRouter: по
идентификатору, по автору с переименованием (`zai-org` → `z-ai`), по автору пресета для голого идентификатора,
по единственной записи с тем же именем после автора (так `kimi-k3.1-pro` у Alibaba находит `moonshotai/…`).

- Модель распознавания, речи, картинок или видео входит в каталог со своим выходом (`transcription`, `speech`,
  `image`, `video`): по `output_modalities` списка, по открытому каталогу OpenRouter или по имени. Эмбеддинги,
  ранжирование, модерация, OCR и realtime не входят (до 2026-12-03 не входили все модели не для текста).
- Неактивная (`active: false`) или неготовая (`is_ready: false`) модель не входит.
- Пресет может назвать, что список не объясняет: имена, которые не берёт ни одна категория (`Preset::$skipPattern`), и
  окончание имени, которого нет в каталоге OpenRouter (`Preset::$referenceTrim`). Модель, которая есть в OpenRouter
  только как `:free`, берёт её окно и модальности, но не цену бесплатного адреса. Так устроен
  [каталог NVIDIA](#nvidia-nim).
- Неизвестная ни списку, ни OpenRouter модель остаётся с осторожными признаками: текст, инструменты, окно 32 768,
  цены нет.

## NVIDIA NIM

Модели, которые NVIDIA размещает у себя (`build.nvidia.com`), по ключу `nvapi-…`. Чат — пресет `nvidia` совместимого
клиента; картинки, эмбеддинги и ранжирование — клиенты `Nvidia\*`. Проверено вживую 2026-12-12; конспект —
`docs/notes/nvidia-api.md` основного репозитория. Решения владельца агента — 2026-12-12
([провайдер NVIDIA](../../brief/models.md#провайдер-nvidia)).

- **Адрес — только облако** `integrate.api.nvidia.com/v1`: свой NIM по `NVIDIA_BASE_URL` не подключается (решение
  владельца), адрес вне списка пресета клиент отвергает. Поэтому заголовок `X-BILLING-INVOKE-ORIGIN: Mercurius`
  (на месте, где Hermes называет себя) уходит только в облако NVIDIA. Заголовки пресета — поле `Preset::$headers`.
- **Тело — строгое.** Схема модели отвергает незнакомое поле (`provider`, `usage` → 400), поэтому в запросе только
  `model`, `messages`, `tools`, `max_tokens`, `temperature`, `stream` с `stream_options` и поле рассуждения своего
  семейства. Сообщение инструмента — без `name`, с текстом строкой.
- **Рассуждение — по семейству** (`Presets::nvidia`). Nemotron принимает `reasoning_effort: none`; уровни есть у Super
  (`low`, `high`) и Ultra (`medium`, `high`) — запрошенный приводится к ближайшему более слабому; у Lightning, Bolt и
  Nano Omni уровней нет, уходит только `none`. Моделям других авторов поле не отправляется: GLM его не слушает, а
  Mistral отвечает 400 «Invalid request». Без запрошенного уровня поле не уходит — действует умолчание модели.
- **Потолок ответа.** Рассуждение считается внутри `max_tokens`, поэтому потолок поднимается до 16 000, когда
  рассуждение не выключено (`Wire::$reasoningFloor`); модели без рассуждения больший потолок принимают.
- **Изображения и видео на вход — только `data:`-ссылкой.** Внешнюю ссылку NVIDIA не скачивает (422 «media could not be
  downloaded»); модель без зрения отвечает 400 — что она читает, говорит каталог.
- **Каталог.** `GET /models` отдаёт только имена, вперемешку с эмбеддингами, фильтрами безопасности, детекторами и
  решателями: общий отсев дополняет `Preset::$skipPattern`. Окно, цена и модальности берутся из каталога OpenRouter:
  имя NVIDIA кончается размером (`-120b-a12b`, `-e4b`), которого там нет, — его снимает `Preset::$referenceTrim`;
  модель, которая есть там только как `:free`, берёт её запись без цены.
- **Имя модели в ответе** — внутреннее имя развёртывания (`private/nvidia/nemotron-3.5-super-120b-a12b`), а не
  вызванная модель: ответ сохраняет имя, по которому модель вызвали (`Preset::$keepsModelName`), иначе расход и
  статистика не сходятся со списками и каталогом.
- **Цена — ноль** (`Preset::$free`, способ оплаты `free`): участникам программы разработчиков NVIDIA API дан
  бесплатно, с лимитом частоты; кредиты NVIDIA отменила в 2025 году. Каталог пресета ставит нулевые цены вместо
  цен OpenRouter, расход вызова — 0 $, а не «неизвестна». Сам API ни стоимости, ни остатка не сообщает.
- **Ошибки.** Тело ошибки — не в форме OpenRouter: `{message, type, code}` шлюза, problem details
  (`{title, status, detail}`) и `{detail: [{msg}]}` валидатора; `ErrorClassifier` берёт текст из любой. 403
  «Authorization failed» — ключ; 404 без JSON — нет такой модели (имя без автора); 410 — модель снята; 429 — без
  `Retry-After`, предел считается по одновременным запросам к **модели** и держится около полутора минут, поэтому
  ошибка несёт ожидание 90 секунд (`Wire::$rateLimitWait`): `RetryingClient` не повторяет сразу, вызывающий уходит на
  другую модель; 503
  `Overloaded` — очередь модели, повторяемо; 400 «payload is below 26214400 bytes» — запрос слишком велик
  (`ContextLength`). Ответ 202 с опросом состояния вживую не встретился и не обрабатывается.
- **Картинки** — `Nvidia\ImagesClient`: у каждой модели свой адрес `ai.api.nvidia.com/v1/genai/<автор>/<имя>`, в теле —
  `prompt` и размер из списка модели (ближайший к запрошенному соотношению), одна картинка на запрос; ответ —
  `artifacts[].base64` (JPEG). Модель становится частью адреса, поэтому принимается только как `автор/имя` из простых
  символов. `MediaApis`: `nvidia` даёт вид `image` формой `FORM_NVIDIA`, адрес настройкой не меняется.
- **Эмбеддинги и ранжирование** — `Nvidia\RetrievalClient`: `POST /v1/embeddings` с обязательным `input_type`
  (`query` или `passage`) и `POST ai.api.nvidia.com/v1/retrieval/<автор>/<имя>/reranking`; до 96 текстов по 32 000
  байт на запрос. В Меркуриусе у них пока нет потребителя: память считает векторы у себя.
- **Речь и распознавание** у NVIDIA — только gRPC (Riva): HTTP-адресов нет, клиент не делается.
- От Hermes взято: профиль провайдера, заголовок, сообщение инструмента без имени; уровней рассуждения, картинок,
  эмбеддингов и ранжирования у него для NVIDIA нет.

## xAI

`ResponsesClient::xai()` — Grok по ключу на `https://api.x.ai/v1` (Responses API, как у Hermes). Агент называет
себя. Усилие — только моделям из списка Hermes (`grok-3-mini`, `grok-4.20-multi-agent`, `grok-4.3`, `grok-4.5`,
`grok-4.6`): у 4.6 до `xhigh`, у прочих до `high`; `none` не шлётся. Ключ кеша беседы — в теле
(`prompt_cache_key`), где его читает xAI; заголовок `x-grok-conv-id` не шлётся: заголовка на запрос в транспорте нет.
`ResponsesClient::grok()` — тот же API по подписке SuperGrok: вместо ключа провайдера — токен доступа, который берётся у
замыкания при каждом запросе. 403 с кодом лимита расходов команды (`personal-team-blocked:spending-limit`) —
`insufficient_credits`, как у Hermes.

## MiniMax и Tencent TokenPlan

`AnthropicClient::compatible()` — чужие модели за Messages API, с известным списком адресов и именем агента:

- **MiniMax** (`minimax`): `https://api.minimax.io/anthropic/v1` или `https://api.minimaxi.com/anthropic/v1`, ключ —
  `Authorization: Bearer` (не `x-api-key`), аргументы инструментов потоком не запрашиваются (MiniMax отвечает
  ошибкой на такой запрос с инструментами). Подписанные блоки мышления MiniMax в историю не возвращаются — как у
  Claude; примет ли MiniMax историю без них, покажет проверка ключом. Список моделей — статический (Hermes).
- **MiniMax Coding Plan** (`minimaxPlan()`): тот же адрес MiniMax, вместо ключа провайдера — токен доступа, который берётся у
  замыкания при каждом запросе.
- **Tencent TokenPlan** (`tencent-tokenplan`): `https://api.lkeap.cloud.tencent.com/plan/anthropic/v1`, ключ в
  `x-api-key`; статический список.

## GitHub Copilot

`ModelCatalog/CopilotCatalog::parse()` — модели подписки Copilot из ответа `GET /models` его API, по плагину
`github-copilot` Hermes: только модели чата (`capabilities.type: chat`, конечная точка чата, не скрыты из выбора),
окно — `max_context_window_tokens`, иначе `max_prompt_tokens`; картинки — `supports.vision`, инструменты —
`supports.tool_calls`; цена 0 (платит план). Если скрыты все модели (`model_picker_enabled: false` у каждой — так
отвечает подписка Copilot Free), список читается без этого флага, как у Hermes; модель с `policy.state: disabled`
в подписке не включена — её нет в списке (Hermes её оставляет, вызов упал бы). Модель, которую план всё же отвергает
ответом 400 «The requested model is not supported» (`model_not_supported`), — вне плана:
`LlmException::modelOutsidePlan()` (у Hermes эти слова — признак устаревшего токена). Вход, обмен токена и запросы — в приложении
([GitHub Copilot](../../brief/models.md#github-copilot)): им нужны хранилище секретов и вход владельца агента; запросы идут
обычными `CompatibleClient` (с заголовками редактора) и `ResponsesClient`.

## Видео

`VideoRequest` (модель, описание, длительность, соотношение, разрешение, первый кадр, звук) → `VideoResult` (файл,
тип, цена, задача; что ушло модели после подгонки).

- **`OpenRouter\VideoClient`** — по плагину видео OpenRouter Hermes: `POST /videos`, опрос `GET /videos/{id}` до
  конечного статуса (`completed`, `failed`, `cancelled`, `expired`), файл — `GET /videos/{id}/content` с ключом и
  только с адреса OpenRouter, ссылки ответа (`unsigned_urls`) не берутся. Запрос подгоняется под запись модели в
  открытом списке `GET /videos/models`: ближайшая длительность, высота разрешения и соотношение сторон; `frame_images`
  и `generate_audio` — только где модель их берёт; неизвестная модель уходит как есть. Цена — `usage.cost` задачи.
- **`Alibaba\VideoClient`** — Wan в Alibaba Model Studio: `POST /api/v1/services/aigc/video-generation/video-synthesis`
  с `X-DashScope-Async: enable` на хост ключа (адрес рабочего пространства `ws-*.<регион>.maas.aliyuncs.com` или общий
  региона; путь `/compatible-mode/v1` отбрасывается), опрос `GET /api/v1/tasks/{id}` (`SUCCEEDED`, `FAILED`,
  `CANCELED`, `UNKNOWN`), файл — по `output.video_url` (подписанная ссылка на 24 часа) без ключа и только `https` на
  `aliyuncs.com`. Тело Wan 3.0: `input.media` с `first_frame` (data: URL), `parameters.resolution` (`480P`/`720P`/
  `1080P`), `ratio`, `duration` (2–30), `audio`, `watermark: false`; у Wan 2.x — 720P/1080P, 2–15 секунд, без `audio`.
  Ошибки: квота, бесплатный уровень, долг, бюджет — `InsufficientCredits`; цензура — `ContentFilter`.
  Файл к этому времени уже сделан и оплачен, а ссылка живёт сутки, поэтому оборванное скачивание (сеть, ответ 5xx)
  повторяется до трёх раз с паузой. С каталогом (`downloadDir`) файл идёт на диск потоком, до 2 ГБ: в `VideoResult` —
  путь `file` и пустые `bytes`, файл удаляет вызывающий; без каталога — в память, как раньше. Найдено вживую
  2026-12-07: 20-мегабайтные ролики дважды подряд обрывались на скачивании (`StreamException`), и сделанное видео
  терялось.
- Ожидание и размер в памяти — параметры клиента (по умолчанию 15 минут и 30 МБ).

## Речь

Синтез и распознавание речи моделями OpenRouter — их отдельные API, не чат.

- **`OpenRouter\SpeechClient`** — `SpeechRequest` (модель, текст до 10 000 символов, голос, указания о подаче) →
  `SpeechResult` (файл, тип, голос, `x-generation-id`). `POST /audio/speech` в форме API речи OpenAI. Запрос
  подгоняется под карточку модели `GET /audio/speech/models/{id}` (вариант `:free` — по карточке своей модели):
  голос из её списка (без голоса большинство моделей отказывает; не названный или чужой — первый), формат — сжатый
  первым (`mp3`, `opus`, `aac`, затем `wav`, `flac`, `pcm`); неизвестная модель уходит как есть. Сырой PCM — единственный
  формат части моделей (HeyGen) — приходит с частотой в типе (`audio/pcm;rate=44100;channels=1`, 16 бит) и
  оборачивается в WAV. Цены в ответе нет (по `x-generation-id` она сразу не находится): её считает вызывающий по
  каталогу — у модели с ценой за символ это цена входа на число символов.
- **`OpenRouter\TranscriptionClient`** — `POST /audio/transcriptions`, в отличие от OpenAI — JSON, а не форма:
  `input_audio.data` (base64) и `format` по расширению файла (голосовое Telegram — `ogg`). Ответ — текст и
  `usage` (секунды, токены, `cost`) → `TranscriptionResult`.
- **Каталог всех выходов.** `OpenRouterCatalog::fetch(everyOutput: true)` — `GET /models?output_modalities=all`: без
  параметра OpenRouter отдаёт только модели, пишущие текст, и модели речи, картинок, видео и распознавания в каталог
  не попадают. `ModelInfo::writesText()` и `outputs()` говорят, что модель выдаёт; пустой список выходов — текст.

## Медиа совместимых провайдеров

Распознавание, речь и картинки провайдеров, у которых эти API — в форме OpenAI (обзор документации 2026-12-03;
решение — [Медиа у провайдеров по ключу](../../brief/models.md#медиа-у-провайдеров-по-ключу)).

- **`Provider\MediaApis`** — какие виды даёт провайдер и где: `groq` — распознавание и речь (Orpheus: до 200
  символов, `wav`); `openai` — распознавание, речь, картинки; `deepinfra` — распознавание, картинки (только
  `b64_json`); `zai` — распознавание, картинки (только ссылка); `nebius`, `xai` — картинки. Адрес — адрес пресета или
  свой для провайдеров вне пресетов (`api.openai.com/v1`, `api.x.ai/v1`). Gemini в таблице нет: его модели картинок
  в каталоге — не те, что служит `images/generations` его совместимого адреса (ревью 2026-12-03); до проверки вживую
  не подключён.
- **`OpenAI\AudioClient`** — `POST /audio/speech` (`model`, `input`, `voice`, `response_format`) → `SpeechResult`.
  Текст длиннее предела модели режется по предложениям, части WAV склеиваются (тот же формат — один заголовок, данные
  подряд). Распознавание — формой `POST /audio/transcriptions` в приложении, как у своих адресов.
- **`OpenAI\ImagesClient`** — `POST /images/generations` (`model`, `prompt`, `n`, `response_format=b64_json`, где
  провайдер и модель его берут: GPT Image — нет); токены ответа (`usage`) — в результат, по ним держатся пределы
  соседей. Картинка по ссылке скачивается отдельным клиентом, который даёт вызывающий: без переадресаций и без
  внутренних адресов, ключ туда не уходит, размер ограничен.
- **Каталоги** (`CompatibleCatalog`, `OpenAICatalog`) хранят модели не для текста со своим выходом — см.
  [Каталог совместимого провайдера](#каталог-совместимого-провайдера).

## Antigravity

`Antigravity/AntigravityClient` — клиент сервиса `mercurius-antigravity` (модели плана Google Antigravity через
официальный CLI в своём сервисе): общий Chat Completions с обычным телом (`max_tokens`, `reasoning.effort`). Усилие
доходит до сервиса и при инструментах — диалект OpenAI заменил бы его на `none`. Сервис отвечает ошибками в форме
Chat Completions: 429 с `error.resets_at` несёт `resetsAt` и не повторяется, 422 (нарушение правил вызова) — не
повторяемая ошибка запроса. Таймауты потока длиннее обычных: CLI стартует секунды, а модель может думать минуты.
Стоимость сервис не сообщает.

## Проверки

- `composer check` — PHPUnit, PHPStan (уровень `max`), Psalm (`errorLevel="1"`); юнит-тестам сеть не нужна, HTTP
  подменяется фейковым клиентом.
- `composer test-integration` — группа `integration`: настоящий вызов OpenRouter с `OPENROUTER_API_KEY`; запускается
  на сервере проекта, не в CI.
- CI (`.github/workflows/ci.yml`): одна задача, PHP 8.2 (другая версия — вручную через `workflow_dispatch`), push и
  pull request в `master`, изменения только в `*.md` не запускают, `cancel-in-progress`, кеш Composer и анализаторов,
  10 минут; без сети и секретов — группа `integration` в CI не входит.

## Связь с Меркуриусом

- [Абстракции, обязательные с начала](../../brief/requirements.md#абстракции-обязательные-с-начала) — зачем единый интерфейс модели.
- [Стек](../../brief/requirements.md#стек) — сеть к модели через VLESS.
- [Как сделано: мессенджер, модель и участники](../../brief/architecture.md#как-сделано-мессенджер-модель-и-участники) — компонент в ядре, повторы, учёт расхода.
- [Провайдеры моделей: OpenRouter и OpenAI](../../brief/models.md#провайдеры-моделей-openrouter-и-openai) — OpenAI, Responses, Anthropic, Bedrock, профиль провайдера.
- [Как сделано: провайдер OpenAI](../../brief/models.md#как-сделано-провайдер-openai) — что найдено ревью адаптера.
- [Провайдеры Gemini и Vertex](../../brief/models.md#провайдеры-gemini-и-vertex) — профили, настройки и каталоги в приложении.
- [Codex по подписке ChatGPT](../../brief/models.md#codex-по-подписке-chatgpt) — провайдер `chatgpt:` в приложении.
- [Надёжность инструментов и решения о модели](../../brief/models.md#надёжность-инструментов-и-решения-о-модели) — `toolReliable()`.
- [Выбор моделей под задачу](../../brief/models.md#выбор-моделей-под-задачу) — как приложение пользуется каталогом.
- [Качество кода и CI](../../brief/requirements.md#качество-кода-и-ci) — общие правила проверок.
