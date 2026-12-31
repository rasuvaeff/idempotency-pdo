# rasuvaeff/idempotency-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/idempotency-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/idempotency-pdo/downloads)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)
[![Build](https://github.com/rasuvaeff/idempotency-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/idempotency-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/idempotency-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/idempotency-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/idempotency-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/idempotency-pdo)
[![License](https://poser.pugx.org/rasuvaeff/idempotency-pdo/license)](https://packagist.org/packages/rasuvaeff/idempotency-pdo)

[English version](README.md)

Хранилище для [`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency)
поверх обычного соединения `PDO`: SQLite, MySQL, MariaDB и PostgreSQL, без
слоя абстракции базы данных и без фреймворка.

> Пользуетесь AI-ассистентом? В [llms.txt](llms.txt) лежит компактный справочник по API.

## Требования

- PHP 8.3+
- `ext-pdo` и драйвер вашей базы: `pdo_sqlite`, `pdo_mysql` или `pdo_pgsql`
- `rasuvaeff/idempotency` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ или PostgreSQL 9.5+

## Установка

```bash
composer require rasuvaeff/idempotency-pdo
```

## Использование

Передайте хранилищу соединение PDO и часы и отдайте его middleware ядра:

```php
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\IdempotencyPdo\IdempotencySchema;
use Rasuvaeff\IdempotencyPdo\PdoIdempotencyStorage;

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// один раз: создаёт таблицу и индекс
IdempotencySchema::create($pdo);

$storage = new PdoIdempotencyStorage(pdo: $pdo, clock: $clock, claimTtlSeconds: 300);

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: $scopeResolver,
);
```

Ключ — это одна строка. `claim()` вставляет её как захват в работе, и
атомарность даёт первичный ключ. `store()` превращает строку в готовую
запись, `release()` удаляет её. `PdoIdempotencyStorage` реализует также
`ClaimedFingerprintProvider` и `ClaimedDeadlineProvider`, поэтому middleware
отличает повторно использованный ключ от дубликата и добавляет `Retry-After`
к ответу 409.

### Конструктор

| Аргумент | По умолчанию | Смысл |
|---|---|---|
| `pdo` | — | соединение в режиме `PDO::ERRMODE_EXCEPTION` (по умолчанию с PHP 8.0) |
| `clock` | — | те же часы, что у middleware |
| `table` | `idempotency_keys` | имя таблицы, можно `schema.table`; проверяется как идентификатор |
| `claimTtlSeconds` | `3600` | сколько захват держит ключ, прежде чем считается брошенным; должен быть дольше самого медленного запроса |
| `gcDivisor` | `1000` | примерно один успешный захват из стольких заодно удаляет истёкшие строки; `0` это выключает |

### Схема

Пакет не запускает миграций. `IdempotencySchema` отдаёт готовые команды, а
выполняете вы их тем инструментом, которым уже пользуетесь:

```php
foreach (IdempotencySchema::forDriver('mysql', 'idempotency_keys') as $statement) {
    echo $statement, ";\n";
}
```

| Метод | Возвращает |
|---|---|
| `IdempotencySchema::forDriver(string $driver, string $table = 'idempotency_keys')` | команды для `sqlite`, `mysql` (MySQL и MariaDB) или `pgsql` |
| `IdempotencySchema::forConnection(PDO $pdo, string $table = 'idempotency_keys')` | команды для базы, к которой подключено соединение |
| `IdempotencySchema::create(PDO $pdo, string $table = 'idempotency_keys')` | ничего; выполняет команды, падает, если таблица уже есть |

У таблицы те же колонки и тот же индекс, что у таблицы из
`rasuvaeff/yii3-idempotency-db`. Оба хранилища читают строки друг друга и
работают на таблице друг друга, поэтому переход с одного на другое не требует
переноса данных.

Отличаются два типа и только на MySQL и MariaDB. Колонка `claimed` здесь
`boolean`, а в той миграции `bit(1)`, что ничего не меняет. Колонка `key`
здесь `varbinary`, а там `varchar`: при сравнении по умолчанию на обоих
серверах ключ `varchar` не различает регистр, поэтому запрос с ключом
`order-1` получает запись ключа `Order-1`. Если ваша таблица создана тем
пакетом или версией 0.1.0 этого, сделайте ключ двоичным:

```sql
ALTER TABLE idempotency_keys MODIFY `key` varbinary(255) NOT NULL;
```

На MySQL и MariaDB колонка `body` имеет тип `longtext`; на остальных базах
`text` не ограничен. Тело, которое не является корректным UTF-8 или содержит
нулевой байт, хранится в base64.

### Запрос, переживший свой захват

Захват старше `claimTtlSeconds` принадлежит запросу, который умер. Следующее
чтение удаляет его, и следующий захват перехватывает ключ. Если первый запрос
был просто медленным, он завершится позже и обнаружит, что ключ уже не его: у
каждого захвата свой токен, `store()` и `release()` ставят его в `WHERE`, и
опоздавший вызов ничего не меняет и возвращает `false`. Объект хранилища не
держит состояния запроса, поэтому один экземпляр обслуживает сколько угодно
одновременных запросов.

### Откат на 0.2.0

0.2.1 и новее хранят заголовок ответа не в UTF-8 как `["base64", …]`. 0.2.0 такую
запись прочитать не может: запрос с её ключом падает с
`InvalidRecordRowException`, в том числе когда запись уже истекла.

- После отката запустите `deleteExpired()` и повторите, когда выйдет TTL
  записей, сделанных 0.2.1. Он удаляет истёкшие.
- Не удаляйте неистёкшие записи: повтор такого запроса выполнит обработчик ещё
  раз.

### Уборка

Ключ используется один раз, поэтому чтение редко встречает истёкшие строки.
Удалить их можно двумя способами:

- `gcDivisor`: примерно один успешный захват из стольких запускает уборку.
  Неудачная уборка никогда не проваливает захват, за которым идёт, если
  только у вызывающего не открыта транзакция.
- `deleteExpired()` по расписанию, с `gcDivisor: 0`:

```php
$deleted = $storage->deleteExpired();
```

### Транзакции

Хранилище не открывает транзакций и никогда не завершает транзакцию
вызывающего.

Без открытой транзакции захват сразу виден всем остальным соединениям,
поэтому одновременный дубликат немедленно получает свой 409.

Внутри транзакции того же соединения захват и запись фиксируются или
откатываются вместе с бизнес-данными: откатившийся запрос не оставляет ключа.
Дубликат, пришедший в это время, ждёт на первичном ключе, пока транзакция не
закончится. Отклонённый захват на PostgreSQL не является упавшей командой и
потому не обрывает транзакцию.

На MySQL и MariaDB два запроса, спорящие за ключ с только что истёкшим
захватом, могут получить взаимную блокировку на индексе. Вне транзакции
хранилище читает её как «ключ занят». Внутри транзакции база уже откатила
её, и `PDOException` доходит до вызывающего.

### Объект PDO внутри фреймворка

Давайте хранилищу объект `\PDO` того соединения, через которое пишет ваш код:
`$connection->getNativeConnection()` в Doctrine DBAL,
`DB::connection()->getPdo()` в Laravel. Хранилище на другом соединении продолжит работать, но вне транзакции, открытой приложением.

Хранилище держит тот объект, с которым его создали, а фреймворк при
переподключении этот объект заменяет: Laravel — после потери соединения,
Doctrine DBAL — после `close()`. Хранилище, созданное до переподключения,
остаётся с соединением, которым фреймворк уже не пользуется. В коротком запросе
это не проявляется. В долгоживущем процессе — воркер очереди, Octane,
RoadRunner — не держите хранилище синглтоном: создавайте его на задачу или на
запрос (`scoped()` в контейнере Laravel) из объекта PDO, который соединение
держит в этот момент.

### Ошибки

| Исключение | Когда |
|---|---|
| `InvalidArgumentException` | неверное имя таблицы, неподдерживаемый драйвер, соединение без исключений при ошибках, `claimTtlSeconds` меньше 1, отрицательный `gcDivisor`; `store()` записи, не принадлежащей захвату |
| `Exception\InvalidRecordRowException` | строка таблицы не описывает запись |
| `PDOException` | всё остальное, о чём сообщает база |

## Безопасность

- Каждое значение уходит в базу связанным параметром. Имя таблицы —
  единственный идентификатор из конфигурации: оно проверяется по
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` и берётся в кавычки.
- Имя таблицы — это конфигурация, а не пользовательский ввод. Не собирайте
  его из запроса.
- Ключи сравниваются побайтно на каждой поддерживаемой базе, созданной через
  `IdempotencySchema`.
- В таблице лежат полные тела и заголовки ответов. Middleware ядра уже не
  сохраняет `Set-Cookie`; всё равно считайте таблицу чувствительной и
  разделяйте ключи по вызывающим через scope resolver.
- Хранилище не меняет атрибуты соединения и не открывает своих соединений.

## Примеры

Исполняемые скрипты лежат в [`examples/`](examples/).

## Разработка

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` проверяет хранилище на SQLite в памяти. Набор Integration
по умолчанию идёт на файле SQLite, а на живом сервере — когда
`IDEMPOTENCY_TEST_DB` равно `mysql`, `mariadb` или `pgsql`:

```bash
docker run -d --name idem-mysql -p 3306:3306 -e MYSQL_DATABASE=idempotency -e MYSQL_ROOT_PASSWORD=idempotency mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e IDEMPOTENCY_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
