# rasuvaeff/json-ld

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/json-ld/v)](https://packagist.org/packages/rasuvaeff/json-ld)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/json-ld/downloads)](https://packagist.org/packages/rasuvaeff/json-ld)
[![Build](https://github.com/rasuvaeff/json-ld/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/json-ld/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/json-ld/php)](https://packagist.org/packages/rasuvaeff/json-ld)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

Процессор JSON-LD 1.1 для PHP: expand, compact, frame, flatten, Node API, конвертация в RDF, N-Quads
и каноникализация RDF-датасетов W3C RDFC-1.0.

Пакет **читает** JSON-LD: превращает документы в развёрнутую/сокращённую/выстроенную по frame/плоскую форму, граф узлов
или RDF. Это не генератор schema.org-разметки — чтобы выводить
`<script type="application/ld+json">` на своих страницах, используйте
[rasuvaeff/yii3-seo](https://github.com/rasuvaeff/yii3-seo).

> Работаете с AI-ассистентом? [llms.txt](llms.txt) — компактный API-справочник,
> который можно передать модели.

## Объём

| Поддержано | Не реализовано |
|---|---|
| Expand, flatten, Node API (`Graph\Document`) | Режим обработки JSON-LD 1.0 |
| Compaction (`JsonLd::compact`, с 1.1) | Опция `ordered`: вывод всегда в порядке кодовых точек |
| Framing (`JsonLd::frame`, с 1.2) | |
| `toRdf` / `fromRdf`, N-Quads | |
| Каноникализация RDFC-1.0 (`Rdf\Canonicalizer`) | |

## Требования

- PHP 8.3–8.6
- `ext-json`, `ext-mbstring`
- `psr/http-client` ^1.0, `psr/http-factory` ^1.0, `psr/http-message` ^1.0 || ^2.0

## Установка

```bash
composer require rasuvaeff/json-ld
```

## Использование

```php
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\Loader\MapContextLoader;
use Rasuvaeff\JsonLd\ProcessingOptions;

$options = new ProcessingOptions(
    base: 'https://example.com/page',
    loader: new MapContextLoader(['https://schema.org/' => ['@context' => ['@vocab' => 'https://schema.org/']]]),
);

$expanded = JsonLd::expand($document, $options);   // список node/value-объектов
$compact  = JsonLd::compact($document, ['@vocab' => 'https://schema.org/'], $options); // сокращение по контексту
$framed   = JsonLd::frame($document, ['@context' => ['@vocab' => 'https://schema.org/'], '@type' => 'Article'], $options); // дерево по frame
$flat     = JsonLd::flatten($document, $options);  // узлы по @id, blank-узлы _:b0, _:b1, ...
$graph    = JsonLd::document($document, $options)->defaultGraph();
$dataset  = JsonLd::toRdf($document, $options);    // Dataset из квадов
$nquads   = JsonLd::serializeNQuads($dataset);
$back     = JsonLd::fromRdf(JsonLd::parseNQuads($nquads));
$hash     = $dataset->canonicalHash();             // SHA-256 канонических N-Quads по RDFC-1.0
```

`$document` — декодированный массив или JSON-строка: inline JSON (начинается с `{` или `[`)
декодируется, любая другая строка — URL документа, который получает загрузчик.

### Классы

| Класс | Назначение |
|---|---|
| `JsonLd` | Фасад: `expand`, `compact`, `frame`, `flatten`, `document`, `toRdf`, `fromRdf`, `serializeNQuads`, `parseNQuads` |
| `ProcessingOptions` | `base`, `documentUrl`, `expandContext`, `loader`, `maxDepth` (по умолчанию 512), `maxBytes` (по умолчанию без лимита), `compactArrays` (по умолчанию true), `compactToRelative` (по умолчанию true), `safe` (по умолчанию false) |
| `FrameOptions` | Умолчания framing: `embed` (по умолчанию `Embed::Once`), `explicit`, `requireAll`, `omitDefault` (по умолчанию false), `omitGraph` (по умолчанию true), `pruneBlankNodeIdentifiers` (по умолчанию true) |
| `Embed` | Флаг `@embed`: `Always`, `Once`, `Never` |
| `RdfDirection` | `rdfDirection` для `toRdf`/`fromRdf`: `I18nDatatype`, `CompoundLiteral` |
| `Expander`, `Flattener` | Алгоритмы за фасадом |
| `Iri` | Разбор по RFC 3986 и разрешение относительных ссылок |
| `Loader\ContextLoaderInterface`, `LoadedContext` | Как загружаются удалённые контексты и документы |
| `Loader\InlineContextLoader` | По умолчанию: разбирает inline JSON, отвергает любой URL, без I/O |
| `Loader\MapContextLoader` | Фиксированная карта URL → декодированный документ, точное совпадение, без I/O |
| `Loader\PsrContextLoader` | PSR-18 клиент, политика URL, лимит размера тела |
| `Graph\Document`, `Graph`, `Node`, `Value` | Node API (ниже) |
| `Rdf\Dataset`, `Quad`, `Iri`, `BlankNode`, `Literal`, `NQuads` | RDF-модель и N-Quads |
| `Rdf\Vocabulary` | IRI терминов RDF/XSD (`RDF_TYPE`, `XSD_STRING`, `RDF_LANGSTRING`, ...) |
| `Rdf\Canonicalizer`, `CanonicalForm`, `HashAlgorithm` | RDFC-1.0 (ниже) |
| `Exception\JsonLdException`, `ErrorCode` | Ошибки (ниже) |

### Compaction

`JsonLd::compact($input, $context, $options)` раскрывает документ, затем сокращает его
терминами, compact IRI, `@vocab`, алиасами ключевых слов и контейнерами (`@list`, `@set`,
`@language`, `@index`, `@id`, `@type`, `@graph`, `@nest`) контекста — как `compact()`
из W3C JSON-LD 1.1 API. Поддержаны scoped-контексты, `@reverse`, `@included` и
property-valued индексы.

```php
$compact = JsonLd::compact(
    ['@id' => 'https://example.com/a', 'https://schema.org/name' => 'Alice'],
    ['@vocab' => 'https://schema.org/'],
);
// ['@context' => ['@vocab' => 'https://schema.org/'], '@id' => 'https://example.com/a', 'name' => 'Alice']
```

- `$context` — декодированный контекст, карта с ключом `@context`, inline JSON-строка
  или URL, который идёт через загрузчик (без неявного I/O); `null` — сокращение без терминов.
- Результат начинается с `@context`, если контекст не пуст; несколько узлов верхнего
  уровня собираются в массив `@graph`.
- `ProcessingOptions(compactArrays: false)` оставляет одиночные значения в массивах;
  `compactToRelative: false` не делает document-relative IRI относительными к базовому IRI.
- `expand(compact(x))` равно `expand(x)` — compaction не меняет данные.

### Framing

`JsonLd::frame($input, $frame, $options, $frameOptions)` реализует `frame()` из W3C JSON-LD 1.1
Framing: документ раскрывается и превращается в карту узлов, узлы, подходящие под frame,
выстраиваются по нему — вложенными узлами вместо ссылок, — и результат сокращается
`@context` из frame.

```php
$framed = JsonLd::frame($document, [
    '@context' => ['@vocab' => 'https://schema.org/'],
    '@type' => 'Library',
    'holds' => ['@type' => 'Book', '@explicit' => true, 'name' => new \stdClass()],
]);
```

- Сопоставление по `@type`, `@id`, свойствам, wildcard `{}`, match-none `[]`, шаблонам значений
  (`@value`, `@type`, `@language`), шаблонам узлов и списков, `@default` (и `@type` по
  умолчанию), `@requireAll`; `@graph` во frame выстраивает именованные графы, `@reverse`
  вкладывает узлы, ссылающиеся на найденный, поддержан `@included`. У свойства один шаблон.
- Несовпавший `@id` или `@type`, а также match-none свойство, которое у узла есть, исключают
  узел. Шаблон узла проверяется на узле, на который ведёт ссылка: один
  `'holds' => ['@type' => 'Book']` находит только узлы, содержащие книгу.
- Флаги на узел во frame (`@embed`: `@always`/`@once`/`@never`, `true`/`false`; `@explicit`;
  `@requireAll`) и `@omitDefault` во frame того свойства, к которому он относится; умолчания — в
  `FrameOptions`. Для ключевых слов framing можно задать алиасы в `@context` frame. Циклы не
  вкладываются: узел, который уже вкладывается, становится ссылкой.
- **`{}` и `[]` во frame различаются.** Inline JSON сохраняет разницу сам. Во frame из PHP-массивов
  wildcard пишется как `new \stdClass()`; голый `[]` — пустой массив (match none), кроме
  frame целиком и `@graph` верхнего уровня, где `[]` означает `{}`. Результат — PHP-массивы,
  поэтому пустой объект в нём — `[]`.
- Лимиты для недоверенного ввода: узлы вкладываются не глубже `ProcessingOptions::$maxDepth`
  (`document nested too deeply`), в результате не больше `FrameOptions::$maxNodes` узлов и
  ссылок, по умолчанию 100 000 (`document too large`) — `@always` может повторять общие узлы
  экспоненциально.
- Frame, заданный URL, идёт через загрузчик, как любой документ, с той же политикой URL; его
  относительный `@context` разрешается от URL самого frame.
- Без `@graph` верхнего уровня во frame все графы сливаются перед сопоставлением; с ним
  выстраивается только граф по умолчанию.
- `FrameOptions(omitGraph: false)` всегда возвращает `@graph`; `pruneBlankNodeIdentifiers`
  (по умолчанию true) убирает идентификаторы blank-узлов, встретившихся один раз; умолчание
  `@null` становится `null`.
- Субъекты обходятся в порядке кодовых точек идентификаторов, вывод детерминирован
  (`ordered` из спецификации; отключить его нельзя).
- Ошибки: `invalid frame` (не один объект; `@id`/`@type` — blank-узел или остался относительным
  после разрешения от базового IRI),
  `invalid @embed value` (всё, кроме трёх значений 1.1, включая `@last`/`@link` из 1.0).

### Node API

`JsonLd::document()` строит графы из node map — той же структуры, что и flatten, — поэтому
каждый node-объект документа, включая вложенные, становится узлом своего графа, а
вложенные объекты превращаются в ссылки:

```php
$article = $graph->node('https://example.com/articles/1');
$author  = $article?->reference('https://schema.org/author');   // вложенный, без @id: всё равно достижим
$author?->id();                                                 // "_:b0"
$author?->value('https://schema.org/name');                     // "Alice"

foreach ($node->valueObjects('https://schema.org/name') as $name) {
    $name->value; $name->language; $name->type; $name->direction;
}
```

- Узлы без `@id` получают метки blank-узлов `_:b0`, `_:b1`, … в порядке обхода
  алгоритма; метки blank-узлов из входа переименовываются так же. Для одного и того же
  входа метки стабильны, но это не метки входа. IRI сохраняются.
- Узлы идут в порядке документа. Голая ссылка (`{"@id": "…"}`, которую ничто не описывает)
  — узел без свойств, поэтому `reference()` её разрешает.
- `Node`: `id()`, `types()`, `hasType()`, `properties()`, `values()` (скаляры),
  `value()`, `valueObjects()` (`Graph\Value` с языком, типом данных и направлением),
  `references()`, `reference()`, `toArray()` (плоский node-объект).
- `Graph`: `nodes()`, `node($id)`, `byType($iri)`; `Document`: `defaultGraph()`,
  `graph($name)`, `graphs()`, `Document::fromExpanded($expanded)`.

### Каноникализация RDF-датасетов

`Rdf\Canonicalizer` реализует [RDFC-1.0](https://www.w3.org/TR/rdf-canon/): у двух
датасетов одинаковые канонические N-Quads ровно тогда, когда они изоморфны.

```php
use Rasuvaeff\JsonLd\Rdf\Canonicalizer;
use Rasuvaeff\JsonLd\Rdf\HashAlgorithm;

$dataset->canonicalNQuads();   // отсортированные канонические N-Quads, blank-узлы _:c14n0, _:c14n1, ...
$dataset->canonicalHash();     // hex SHA-256 от canonicalNQuads()
$dataset->equals($other);      // изоморфизм: одинаковые канонические N-Quads

$form = (new Canonicalizer(hashAlgorithm: HashAlgorithm::Sha384, workFactor: 4))->canonicalize($dataset);
$form->nquads;                 // канонические N-Quads
$form->issuedIdentifiers;      // ['_:e0' => '_:c14n0', ...] метка входа => каноническая метка
$form->hash();                 // дайджест тем же алгоритмом
```

**Poison-графы.** Некоторым датасетам (клики blank-узлов) нужна факториальная работа.
Если у `n` blank-узлов совпадает first-degree хеш, Hash N-Degree Quads может выполниться
не больше `workFactor × n` раз на blank-узел (по умолчанию `workFactor` 4), что ограничивает
прогон `workFactor × n²` вызовами; дальше бросается
`Exception\CanonicalizationLimitException` (код `canonicalization limit exceeded`).
Легитимным симметричным формам — циклу, списку одинаковых значений — нужно около `n`
вызовов на blank-узел. `canonicalNQuads()`, `canonicalHash()` и `equals()` тоже могут его
бросить.

**Известное ограничение RDFC-1.0 в нынешней редакции.** Hash Related Blank Node не учитывает
имя графа связи. Если два blank-узла отличаются только тем, *в каком графе* лежат их связи
(`_:a p _:x` в `<g>` и `_:a p _:y` в графе по умолчанию, у `_:b` наоборот), их хеши
совпадают, и спецификация разрешает ничью порядком входа: тот же датасет в другом порядке
квадов может получить другую, столь же корректную каноническую форму, и `equals()` вернёт
`false`. Метки blank-узлов на результат не влияют; на датасетах без именованных графов
эффекта не было ни в одном из 180 000 сгенерированных порядков.

### Безопасный режим

Алгоритмы JSON-LD молча пропускают то, что не могут выразить: ключ без определения в
контексте, значение вне узла, узел или свойство, имя которых не абсолютный IRI, при переводе
в RDF. Подпись или хеш тогда покрывают меньше, чем сказано в документе. С опцией `safe` это
ошибка:

```php
use Rasuvaeff\JsonLd\Exception\DataLossException;
use Rasuvaeff\JsonLd\JsonLd;
use Rasuvaeff\JsonLd\ProcessingOptions;

try {
    $hash = JsonLd::toRdf($json, new ProcessingOptions(safe: true))->canonicalHash();
} catch (DataLossException $loss) {
    $loss->getMessage(); // data loss: "nmae" does not expand to an IRI at "/author/nmae"
    $loss->pointer;      // "/author/nmae", JSON Pointer; null, если потерю нашёл перевод в RDF
}
```

- По умолчанию выключен; документ, который проходит, даёт одинаковый результат с опцией и без
  неё. Действует во всех операциях с `ProcessingOptions`; у `fromRdf` свой аргумент `safe`
  (узлы списков и составные литералы, в которых сказано больше, чем вмещают `@list` и `@value`).
- `null` и пустые списки ничего не сообщают и потерей не считаются. `@index` не входит в RDF,
  поэтому `toRdf` о нём не сообщает. Фрейминг отбирает узлы: то, что не вошло во фрейм, не потеря.
- **Передавайте документ строкой JSON.** Массивы PHP не различают `{}` и `[]`, а также
  `{"0": …}` и `[…]`; в строке безопасный режим такие объекты отклоняет, а в массивах PHP и в
  документах от загрузчика разницы уже нет.
  Ключ объекта, который начинается с U+0000, тоже отвергается.
- Не видно того, что меняет сам декодер JSON в PHP: из повторных ключей остаётся последний,
  целое больше 64 бит становится дробным. `useNativeTypes` у `fromRdf` превращает `"01"` в `1`,
  как и просили.

### Ошибки

Все исключения наследуют `Exception\JsonLdException`; `errorCode()` возвращает
`Exception\ErrorCode` — это контракт, по которому ветвиться. Сообщение — для людей: оно
равно коду ошибки, если процессору нечего добавить (отказ загрузчика, синтаксическая
ошибка JSON).

Список кодов открыт: минорный релиз может добавить case в `ErrorCode`, поэтому в `match` по
нему нужна ветка `default`.

| Исключение | Коды ошибок |
|---|---|
| `InvalidContextException` | коды W3C для контекстов: `invalid term definition`, `invalid remote context`, … |
| `InvalidInputException` | коды W3C для документа (`invalid @id value`, …); `document nested too deeply`, `document too large` |
| `ContextRecursionException` | `context overflow`, `recursive context inclusion` |
| `DocumentLoadingException` | `loading remote context failed`, `loading document failed` |
| `InvalidJsonException` | `loading document failed` (inline JSON, который не JSON или не объект/массив) |
| `InvalidNQuadsException` | `invalid N-Quads` |
| `CanonicalizationLimitException` | `canonicalization limit exceeded` |
| `DataLossException` | `data loss` |

Пять кодов — собственные коды процессора: `document nested too deeply`, `document too large`,
`invalid N-Quads`, `canonicalization limit exceeded`, `data loss`. `recursive context inclusion` — код
JSON-LD 1.0, который всё ещё ожидает тестовый набор W3C; все остальные — коды ошибок
W3C JSON-LD 1.1 API.

**Что бы ни бросил загрузчик** — `DocumentLoadingException`, исключение PSR-18, любой
`Throwable`, — вызывающий получает `DocumentLoadingException`: `loading remote context
failed` для контекста, `loading document failed` для самого документа, исключение
загрузчика — в `getPrevious()`. Одно исключение — из самого алгоритма W3C: scoped-контекст
определения термина, который не удалось загрузить, сообщается как `invalid scoped context`
(`InvalidContextException`), а `DocumentLoadingException` — в его `getPrevious()`.

## Безопасность

- **Никакого неявного I/O.** Загрузчик по умолчанию не обращается ни к сети, ни к файловой
  системе: удалённый `@context` завершается `loading remote context failed`, пока вы не
  передали `ContextLoaderInterface`. Для известных контекстов лучше `MapContextLoader`.
- `PsrContextLoader` принимает необязательную политику URL (`Closure(string): bool`) и лимит
  размера тела (по умолчанию 1 МиБ). Документы недоверенные: белый список хостов, запрет
  приватных диапазонов, таймауты на PSR-18 клиенте.
- **Недоверенные JSON-строки.** `ProcessingOptions(maxBytes: …)` ограничивает длину inline
  JSON-строки до декодирования (`document too large`); `maxDepth` (по умолчанию 512)
  ограничивает вложенность и при декодировании строки, и при expand
  (`document nested too deeply`). Цепочка удалённых контекстов обрывается на 64
  (`context overflow`).
- **Подпись и хеш.** Включайте `ProcessingOptions(safe: true)`, иначе ключ, которого нет в
  контексте, не попадёт в подписанное (см. [Безопасный режим](#безопасный-режим)).
- **RDFC-1.0** ограничен work factor (см. выше).

## Примеры

Исполняемые скрипты без сети — в [examples/](examples/):

| Скрипт | Что показывает |
|---|---|
| [`expand_article.php`](examples/expand_article.php) | expand schema.org Article/VideoObject с `@graph` |
| [`context_features.php`](examples/context_features.php) | префиксы, `@vocab`, алиасы ключевых слов, `@container` |
| [`loaders.php`](examples/loaders.php) | загрузчик по умолчанию отвергает URL; `MapContextLoader`; коды ошибок; лимиты входа |
| [`frame.php`](examples/frame.php) | `frame`: вложение, `@explicit`, `@default`, `Embed::Never`, `omitGraph`, неверный frame |
| [`flatten_node_api.php`](examples/flatten_node_api.php) | `flatten`, Node API, вложенные узлы, значения с языком |
| [`rdf.php`](examples/rdf.php) | `toRdf`, N-Quads, обратно через `fromRdf` |
| [`canonicalize.php`](examples/canonicalize.php) | RDFC-1.0: канонические N-Quads, хеши, выданные метки, лимит poison-графов |
| [`safe_mode.php`](examples/safe_mode.php) | `safe`: опечатка в ключе и относительный IRI отклоняются до хеширования |
| [`html_script.php`](examples/html_script.php) | извлечение блоков `application/ld+json` со страницы |

Примеры обязаны выполняться без фатальных ошибок и соответствовать
документированному публичному API.

## Навык для AI-агентов

Пакет поставляет навык: [`resources/skills/rasuvaeff-json-ld/SKILL.md`](resources/skills/rasuvaeff-json-ld/SKILL.md)
(раздаётся через `extra.skills`).

## Соответствие спецификации

- Тестовый набор W3C JSON-LD Framing лежит в `tests/fixtures/w3c` (`frame/`, из
  w3c/json-ld-framing на коммите, указанном в его `LICENSE.md`): framing проходит 72 из 73
  случаев JSON-LD 1.1; единственный пропущенный ожидает теги языка в нижнем регистре, чего
  этот процессор не делает (JSON-LD 1.1 это допускает). 19 случаев режима 1.0 перечислены в
  `W3cFrameTest`.
- Тестовый набор W3C JSON-LD API (expand, compact, flatten, toRdf, fromRdf) лежит в
  `tests/fixtures/w3c` и проходит целиком, кроме тестов режима обработки 1.0 и одного
  случая flatten, которому нужна compaction внутри `flatten()`. Compaction проходит 234 из 234
  случаев JSON-LD 1.1; 13 случаев режима 1.0 перечислены в `W3cCompactTest`. Тестовые данные принадлежат W3C и используются по
  [лицензии W3C Test Suite и 3-clause BSD](tests/fixtures/w3c/LICENSE.md)
  (Copyright W3C and the JSON-LD Working Group).
- Тестовый набор W3C RDF Dataset Canonicalization лежит в `tests/fixtures/rdf-canon` и
  проходит целиком: 64 evaluation-теста (SHA-256 и SHA-384), 21 тест карты выданных меток
  и негативный тест poison-графа — 86 из 86, без пропусков
  ([лицензия](tests/fixtures/rdf-canon/LICENSE.md), Copyright W3C).

## Разработка

PHP/Composer на хосте нет — всё через Docker-образ `composer:2`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Или через Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` и `make mutation` ставят `pcov` внутри контейнера
`composer:2` — в базовом образе нет coverage-драйвера.

## Лицензия

[BSD-3-Clause](LICENSE.md)
