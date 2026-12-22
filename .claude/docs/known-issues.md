# Известные ловушки

- **`kernel.build_dir` в тестовом контейнере.** `PhpFileLoader` Symfony 7.4 читает этот параметр,
  8.x — нет; без него интеграционные тесты падают только в ячейке 7.4.
- **Теги для своих интерфейсов** регистрировать в `loadExtension()` через
  `registerForAutoconfiguration()`, а не `#[AutoconfigureTag]` на интерфейсе: атрибут на интерфейсе
  из vendor-пакета приложение не подхватывает.
- **`gh run watch` может вернуть 0 на упавшем прогоне.** Итог проверять через
  `gh run view <id> --json conclusion,jobs`.
- **`actions/checkout` по sha делает shallow-клон**; push из такого клона отклоняется как
  "fetch first" — нужен `fetch-depth: 0`.
- **Пороги Infection** (`infection-min-msi`, `infection-min-covered-msi` в `checks.yml`) = замер минус запас,
  с датой замера (UTC) в комментарии; пересчитывать при заметном изменении тестов.
- **`exec()` портит вывод с путями**: режет по строкам и срезает пробелы в конце строки, поэтому
  `git ls-files -z` через него теряет символы в именах. Читать через `proc_open` целиком. В тестах не
  читать stdout и stderr из двух pipe по очереди (deadlock при заполненном буфере) — stderr писать в файл.
- **Код должен разбираться на PHP 8.2** (bundle-standard v3, профиль `php82`): без типизированных констант
  (`const string X` — 8.3) и без `new X()->m()` / `new X()(...)` (8.4) — только `(new X())->m()`. PHPStan (`phpVersion.min: 80200`) ловит
  типизированную константу (`classConstant.nativeTypeNotSupported`), `new X()->m()` не ловит ни один
  инструмент на 8.4 — только `php -l` в job «minimal» (PHP 8.2) и ячейки PHPUnit на 8.2. Шаблоны
  Rector (`withPhpVersion(PHP_82)`) и CS-Fixer (`new_expression_parentheses`) обратно не поднимают.
  `#[Override]` (8.3) допустим: на 8.2 атрибут не инстанцируется. Функции 8.4 (`array_any/all/find`) —
  только с `symfony/polyfill-php84` в `require`.

## OTLP-мост (1.0.0, 2026-10-25 UTC)

- **`AttributesInterface` SDK без generic-типа** → `missingType.iterableValue`. Stub в `phpstan.dist.neon` запрещён
  стандартом; `ExportedSpan` хранит массив и строит `Attributes` в `getAttributes()` под одним
  `@phpstan-ignore missingType.iterableValue` с Reason.
- **Наносекунды во float теряют цифры** (Unix ns > 2^53): `SpanMapper` считает `round(seconds * 1e6) * 1000`
  (микросекунды, как `microtime()`).
- **SDK логирует ошибки экспорта сам** (`OpenTelemetry\API\Behavior\Internal\Logging`, `OTEL_PHP_LOG_DESTINATION`,
  по умолчанию error_log — в CLI это вывод, PHPUnit помечает risky). Мост глобальное состояние не трогает (README:
  `OTEL_PHP_LOG_DESTINATION=none`); `OtlpTransportTest` делает `Logging::disable()` / `reset()`.
- **Ответ OTLP-приёмника парсится в формате запроса**: на protobuf-запрос JSON `{}` даёт «Unexpected wire type» →
  `export()` = false. Тестовый приёмник отвечает пустым телом для protobuf.
- **OTLP нумерует SpanKind с 1**: API SERVER = 2 → в OTLP/JSON `kind: 2` (SPAN_KIND_SERVER), не 3.
- **tracing-bundle не ставит Messenger-middleware сам**: без `OutgoingTraceMiddleware`/`IncomingTraceMiddleware` на
  шине сообщение потребляется в новой трассе. Тестовое ядро задаёт их в `framework.messenger.buses` и
  `in-memory://?serialize=true`.
- **In-memory транспорт забывает очередь на `kernel.reset`**; воркер в тесте — `messenger:consume --limit 1` через
  `Application`, не ручной `Worker`.
- **Symfony 8.1.9 (установленная)**: `WorkerMessageHandledEvent` идёт из `ack()` внутри `handleMessage()`, до
  `WorkerRunningEvent`; обратный порядок покрыт unit-тестом `UnitRecorderTest` (захват на первом событии).
- **Экспортёр строится лениво** (`service_closure`): неверный endpoint (`PsrTransportFactory` бросает на невалидный URL)
  или grpc без пакета падают как экспорт (warning + пауза), а не в terminate-листенере. Литеральный `protocol: grpc` без
  `open-telemetry/transport-grpc` — `LogicException` при сборке.
- **Локально `composer update` падает на roave/security-advisories** (PHP 8.4.17 < 8.4.27) — `--ignore-platform-req=php`.
- **Эквивалентные мутанты** (covered MSI 97 % после ревью): `(string)` ключа заголовка и результата `preg_replace`,
  `ReportedNames::first()` с `= false` (isset), `0.0` → `1.0` в `max()` паузы (сравнение с текущим временем), ранний
  `return null` в `Flusher::sharedPause()` (ошибку без пула ловит `catch`), быстрый путь `strlen <= limit` в
  `SpanMapper::cut()` (`<=` → `<` и его удаление дают тот же результат, только медленнее).

## Ревью 1.0.0 (2026-10-25 UTC)

- **Пауза только в процессе бесполезна под PHP-FPM/cron**: каждый запрос ждал бы `timeout_ms`. `Flusher` делит паузу
  через `FilesystemAdapter` в `%kernel.share_dir%/msstc4symfony_tracing_bridge_otlp` (без share dir — `%kernel.cache_dir%/…`;
  1.0.1, в 1.0.0 был `cache.app`), ключ `msstc4symfony_tracing_bridge_otlp.paused_until`, ошибки кэша
  глотаются (пауза остаётся процессной). Счётчик потерянных — по процессу.
- **Имя спана не в UTF-8 роняет весь batch** (`SpanConverter::setName` бросает «Expect utf-8 encoding»): `SpanMapper`
  заменяет байты ≥ 0x80 на `?`, если строка не UTF-8. Значения атрибутов не в UTF-8 проходят как bytes.
- **Огромное значение атрибута** раздувает batch за лимит приёмника (gRPC 4 MiB) → 4xx → весь batch и пауза:
  строки режутся до 4096 символов (`mb_substr`, как SDK; не-UTF-8 — `substr` по байтам), лимит из
  OTEL_*ATTRIBUTE_VALUE_LENGTH_LIMIT читается в конструкторе `SpanMapper` во время выполнения (`AttributeLimit`), а не в
  скомпилированном контейнере. `substr` по байтам резал бы UTF-8 посреди символа → SDK шлёт `bytes_value`. NAN/INF отбрасываются
  (OTLP/JSON их не кодирует).
- **semconv по типу**: `status` → `http.response.status_code` только int, `exception` → только непустая строка (и
  ERROR тоже), `connection` → `db.namespace` и CLIENT только у DBAL-спанов profiling (маркер `profiling_automatic`).
- **`round()` PHP для float ~1e15 ведёт себя по-разному** на 8.2/8.3 и 8.4 — время округляется вручную.
- **`SpanBuffer` не очищается на `kernel.reset`**: спаны, которые profiling закрывает в `reset()`, приходят после
  flush (−512 < −1024 не помогает — порядок сервисов в resetter не гарантирован) и уходят со следующим экспортом.
  Расхождение со спеком §3.5 («очищается на reset») — сознательное: id спана самодостаточны.
- **Протокол/сжатие из переменных** вне `http/protobuf|http/json|grpc` / `none|gzip` → `LogicException` при первом
  экспорте (как экспорт: warning + пауза).
- **`CreationRecorder` на приоритете −65536**: должен ключевать итоговую обёртку спана после всех create-процессоров.
- **`ResettableServicePass` без приоритетов**: порядок `kernel.reset` = порядок регистрации бандлов. `CreationRecorder`
  поэтому не сбрасывается (WeakMap чистится GC): иначе при мосте раньше ProfilingBundle в bundles.php спаны, которые
  profiling закрывает в reset, теряли запись создания. Тест `testSpansEndedOnKernelResetGoWithTheNextExport` гоняет оба
  порядка (`ENV_BRIDGE_FIRST`).
- **Unit-спан, закрытый profiling в `kernel.reset`** (единица не закрыла свой спан), берёт `holder->current()`; если
  TracingBundle сбросился раньше, спан попадёт в новую трассу. Редко; не исправлено.
- **Общая пауза читается из кэша не чаще раза в секунду** (`SHARED_PAUSE_READ_SECONDS`) в долгоживущем процессе
  (воркер, RoadRunner/FrankenPHP); запрос PHP-FPM читает её один раз (состояние объекта не переживает запрос). Часы,
  переведённые назад, не блокируют чтение (`$now >= readAt`).
- **Сертификаты** (`*_CERTIFICATE`, `*_CLIENT_CERTIFICATE`, `*_CLIENT_KEY`; SDK объявляет только первые) читаются
  через резолверы SDK (`Configuration::has/getString` принимает любые имена): окружение важнее `$_SERVER`. Для HTTP они
  идут в опции HttpClient (`cafile`, `local_cert`, `local_pk`) — `PsrTransportFactory` их игнорирует; для gRPC —
  аргументами `create()`.
- **Ключ атрибута не в UTF-8** роняет конвертер так же, как имя: такие ключи отбрасываются.
- **Не `cache.app` для паузы (1.0.1, 2026-10-25 UTC)**: metrics-bundle считает обращения к пулам приложения
  (`symfony_cache_request{pool="cache.app"}`), и каждый flush давал лишний miss — e2e showcase
  (`metrics.feature:43`, miss 16 → 18 вместо +1) поймал. Теперь свой inline `FilesystemAdapter` (у inline-сервиса нет
  id, metrics-bundle и CacheCollectorPass его не видят; логгер — NullLogger, иначе warning о записи) в
  `kernel.share_dir` (`loadExtension()` выбирает по `hasParameter`, параметр `…pause_dir`). Общий для процессов одного
  каталога (обычно хост/контейнер), не между хостами — с `cache.app` на Redis 1.0.0 делил паузу на кластер. Нет прав
  на запись — пауза процессная. Воркер помнит каталог с конструктора: после `cache:clear` без рестарта может писать в
  пересозданный каталог (воркеры перезапускают после деплоя).
- **`pause_pool` (1.1.0, 2026-10-26 UTC)**: `<service id>` заменяет файловый адаптер этим пулом (межхостовая пауза);
  `pause_dir` тогда не задаётся, адаптер в `services.php` строится лениво (замыкание `$pauseFiles`). Несуществующий id
  валит сборку (`ServiceNotFoundException`), `@id` отклоняется в конфиге. Id не-PSR-6 сервиса сборку не валит —
  `TypeError` при первом создании `Flusher` (проверку класса не делали: у пулов ChildDefinition без класса).
  `services.php` читает `…pause_pool` через второй аргумент замыкания `ContainerBuilder $builder` (`PhpFileLoader`
  подставляет). С пулом на одну ошибку экспорта 2 `getItem` (чтение до экспорта + item для `save`) и 1 `save`.
  Межхостовость требует общий `framework.cache.prefix_seed` (namespace ключей; дефолт — project dir, у
  release-каталогов разный).
- **Явный `~` у строковых опций (исправлено в 1.1.0)**: `stringNode()->cannotBeEmpty()` превращает `null` в `""` и
  отклоняет — `service_name: ~` из README валил сборку. Теперь `scalarNode` + `validate()`: не строка и не null —
  ошибка, `""` → null. Отклонять `""` нельзя: `ValidateEnvPlaceholdersPass` гоняет validate-замыкания с фикстурой `""`
  для `%env(X)%` (на втором раунде ревью так сломались плейсхолдеры, showcase задаёт `service_name: '%env(...)%'`).
  Пустой env в рантайме доходит до параметра как `""` — `ResourceFactory::resource()` и `ExporterSettings::resolve()`
  считают его null. Тест плейсхолдеров: `ContainerBuilder(EnvPlaceholderParameterBag)`, из оптимизирующих
  проходов только `ValidateEnvPlaceholdersPass` (он в optimization, не в merge — без него регрессия не ловится),
  `compile(false)` (с `true` подставились бы значения env и проверялись бы они). Полная сборка бандла требует
  параметров profiling-бандлов. Тесты дефолтов
  проверяют явный `~`, слияние двух конфигов и `""`.
  Нормализация — одно `validate()->always($this->optionalString(...))` на узел (бросает `InvalidArgumentException`,
  Config оборачивает в `InvalidConfigurationException`). `pause_pool` с `%env()%` отклоняется в `loadExtension()`
  (`resolveEnvPlaceholders($v, '%%env(%s)%%') !== $v` → `LogicException`): иначе `service()` получал id плейсхолдера
  `env_<hash>_…` и сборка падала непонятным `ServiceNotFoundException`.
  `service_name: .nan` проходит конфиг как float NAN: `BaseNode::finalize` принимает его за плейсхолдер (NAN !== NAN)
  и validate-замыкания не зовёт → `TypeError` в `ResourceFactory` при первом создании. Квирк Symfony, как у
  `sampling.ratio` в tracing-bundle; не лечим.
- **Тест на `cache.app`** поведенческий: `TestKernel` декорирует `cache.app` `CountingPool`, после запроса обращений 0.

## Logs over OTLP (1.2.0, 2026-10-27 UTC)

- `LogRecordMapper` takes the trace/span ids from the record's `extra` (`TraceLogProcessor`), not the holder: buffering
  Monolog handlers (`fingers_crossed`, `buffer`) call `write()` later, under another span or unit. The flags only come
  from the holder when its trace id matches; otherwise DEFAULT (not sampled).
- `Flusher` is not reentrant (`$flushing` guard): an SDK logger pointed at the app's PSR-3 logger could log during an
  export and fill the log buffer again. `$logs` and `$logExporterFactory` go together (constructor throws otherwise).
- `pausedUntil` is reset after a fully successful flush: with a clock set back an old pause would return.
- `AttributeLimit::valueLength(Signals::LOGS)` reads `OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT`; the explicit
  `setAttributeValueLengthLimit()` would otherwise override the SDK's own reading.
- Rector rewrote `parent::export(...)` inside an anonymous subclass of a test exporter into `new parent(...)`: use the
  `RecordingLogExporter::$onExport` hook instead of subclassing.
- `SpanFlushInterface` now flushes logs too; rename deferred to 2.0.
- 1.2.1: the log handler is built with the logger (boot, `cache:warmup`), so `LogRecordMapper` takes the resource as a
  `service_closure` and builds `LoggerSharedState` on the first record — an unset `%env()%` in `service_name` must not
  fail the warmup (found by the showcase `make check`).
- `SpanMapper` still takes `ResourceInfo` eagerly: harmless while `OtlpEndSpanProcessor` (and so the mapper) is built
  lazily by profiling; if the end-processor chain ever gets built at boot, give it the same `service_closure`.
- 1.2.2: one pause per signal (`ExportPause`, keys `…paused_until` for spans, `…logs_paused_until` for logs). The shared
  pause of 1.2.0/1.2.1 let a collector without a log pipeline (404 on /v1/logs) stop every span — found by the
  showcase e2e after Alloy kept its old config (bind-mounted config, `compose up --build` does not restart Alloy).

## Symfony 8.2 (2026-11-30 UTC)

- Kernel shutdown resets cache pools (`reset(true)`): a decorator of a pool must implement `ResetInterface`. The test
  fixture `CountingPool` (decorates `cache.app`) forwards `reset()`; without it `KernelExportTest` fatals on shutdown.

## open-telemetry/sdk 1.21: `Configuration::getEnum()` подменяет неизвестное значение (2026-12-22 UTC)

С 1.21 `getEnum()` для переменных со списком известных значений (`KnownValues`) вместо неизвестного (`brotli`,
`http/protobuff`) возвращает значение по умолчанию и пишет warning. `ExporterSettings` читает протокол и сжатие через
`CompositeResolver::instance()` (`rawEnum()`: сигнальная переменная → общая → default, `strtolower(trim())`), чтобы
опечатка по-прежнему валила загрузку `LogicException` (1.2.3).
