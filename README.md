# LGsmartthinq — запуск стирки командой

Модуль Majordomo для управления стиральной машиной LG через SmartThinQ API
(`modules/LGsmartthinq/LGAPI.php` — сырой клиент API, `modules/LGsmartthinq/LGsmartthinq.class.php` — обвязка модуля).

## 1. Как запустить команду

Есть три равнозначных способа, все дергают один и тот же код
(`LGsmartthinq.class.php`: `start_wash`, `stop_wash`, `wake_up_device`, `power_off_device`,
`set_custom_program`).

### 1.1. Через связанное свойство объекта (без кода)

Это штатный механизм Majordomo "linkedobject". В админке модуля (`data_source=lgsmarthinq_values`,
вкладка "Данные" на карточке устройства) у значения с `TITLE='command'` или `TITLE='status'`
прописывается `LINKED_OBJECT`/`LINKED_PROPERTY` — внешний объект/свойство, которое будет это
значение менять. Дальше из сценария/голосового навыка/крона:

```php
sg("washer.command", "Start");          // запустить программу, заданную в washer.Programm
sg("washer.command", "Stop");           // остановить
sg("washer.command", "StartSmartMode");   // умный режим из конфига модели (SmartMode), если есть
sg("washer.command", "Pause");            // пауза: приложение LG шлёт на неё ту же OperationStop (состояние PAUSE)
sg("washer.command", "Resume");           // продолжить из паузы (Start с данными из мониторинга и InitialBit=0; не проверено на машинке)
sg("washer.command", "WakeUp");
sg("washer.command", "Off");
sg("washer.command", "SetCustomProgramm");   // прописать свою программу без старта
sg("washer.command", "StartCustomProgramm"); // прописать и сразу запустить свою программу
// либо
sg("washer.status", 1);   // = Start
sg("washer.status", 0);   // = Stop
```

Перед `Start`/`StartCustomProgramm` на объекте `washer` должно быть выставлено свойство
`Programm` — это код курса (см. раздел 2). Для кастомной программы (`SetCustomProgramm`/
`StartCustomProgramm`) дополнительно читаются `washer.SetWash`, `SetSpinSpeed`, `SetWaterTemp`,
`SetRinseOption`, `SetReserve_Time_H`, `SetReserve_Time_M`, `SetLoadItem`, `SetOption1`,
`SetOption2`, `SetSmartCourse` (см. раздел 3, откуда брать значения).

`Stop`/`Pause` машинка принимает всегда (ответ API `0000`), но выполняет только при включённом на её панели «Удалённом
запуске» (бит `RemoteStart` в мониторинге). Включить его командой нельзя (проверено на WTWS3: Start с `RemoteStart=1`
бит не меняет). `Start`/`Resume` от этого режима не зависят. Если режим выключен, модуль всё равно шлёт Stop, пишет
предупреждение в лог (режим отладки) и показывает его в карточке устройства. Результат виден в строках
`stop_wash: …`, `wait_state_change: …`.

Если устройство перепривязали в приложении ThinQ, у него меняется `deviceId` (в логе `0009 Device does not exist`).
Демон сам переносит новый `deviceId` в старую запись и удаляет автоматически созданный дубль, если нашлась ровно одна
такая пара (старая запись пропала из аккаунта 3 опроса подряд, новая того же типа и без привязок). Привязки к объекту,
свойства и методы остаются у старой записи. Если кандидатов несколько, запись не трогается: перенесите привязки руками.

Код: `LGsmartthinq.class.php:propertySetHandle()`.

### 1.2. Прямой вызов метода модуля (из сценария/крона/другого модуля)

Без танцев с `sg`/`gg` — сразу методом, с `device_id` записи из таблицы `lgsmarthinq_devices`:

```php
// запустить стандартный курс по коду
callMethodSafe("LGsmartthinq.start_wash", array($device_id, $course));

// запустить свою программу с параметрами
callMethodSafe("LGsmartthinq.start_wash", array($device_id, $course, array(
    'Course'         => $course,
    'Wash'           => 4,
    'SpinSpeed'      => 5,
    'WaterTemp'      => 2,
    'RinseOption'    => 1,
    'Reserve_Time_H' => 0,
    'Reserve_Time_M' => 0,
    'LoadItem'       => 0,
    'Option1'        => 3,
    'Option2'        => 0,
    'SmartCourse'    => 0,
)));

callMethodSafe("LGsmartthinq.stop_wash", array($device_id));
callMethodSafe("LGsmartthinq.pause_wash", array($device_id));   // = stop_wash, но не шлёт при включённой защите от детей
callMethodSafe("LGsmartthinq.resume_wash", array($device_id));  // продолжить из PAUSE
callMethodSafe("LGsmartthinq.start_smart_mode", array($device_id, 'MODE020')); // готовый старт из SmartMode конфига; без 2-го аргумента - первый режим
callMethodSafe("LGsmartthinq.wake_up_device", array($device_id));
callMethodSafe("LGsmartthinq.power_off_device", array($device_id));
callMethodSafe("LGsmartthinq.set_custom_program", array($device_id, $course, $params)); // прописать без старта
```

`$device_id` — это `ID` записи в таблице `lgsmarthinq_devices` (не `deviceId` из API LG), его видно
в списке устройств в админке модуля или `SELECT ID FROM lgsmarthinq_devices`.

### 1.3. Кнопка в панели модуля

На карточке устройства (админка модуля → список устройств → редактирование конкретного
устройства) есть блок "Стирка": поле с кодом программы и кнопки "Старт"/"Стоп". Дергает
`start_wash`/`stop_wash` напрямую, без параметров кастомной программы — для быстрой проверки
стандартных курсов руками.

## 2. Как получить список курсов (программ) устройства

LG не хранит список курсов в самом модуле — он приходит с сервера LG вместе с описанием модели
и кэшируется на диск при первом обращении:

- `modules/LGsmartthinq/LGAPI_configuration_<deviceType>.json` — конфигурация модели
  (`LGAPI.php:get_device_configuration()`). Качается по `$device->modelJsonUrl`, который приходит
  в списке устройств аккаунта (`LGAPI::get_homes()` / `set_devices()`).
- `modules/LGsmartthinq/LGAPI_localization_<deviceType>.json` — локализация подписей
  (`LGAPI.php:get_device_localization()`). Качается по `$device->langPackProductTypeUri` +
  `$device->langPackModelUri` и сохраняется демоном опроса (`save_device_localization()`) на сутки;
  при сбое скачивания отдаётся прежний файл, повтор не чаще раза в час. Вкладка «Описание работы»
  берёт русский текст из этого файла, а для ключей без русского текста — из встроенного словаря
  `modules/LGsmartthinq/LGHelp_ru.json` (перевод по смыслу, не официальный).

Оба файла появляются в `modules/LGsmartthinq/` сами по себе, как только модуль хоть раз дернул
`get_device_configuration()`/`get_device_localization()` для устройства (это происходит при
`start_command`/`send_command`, которые используются во всех трёх способах выше).

Что смотреть в `LGAPI_configuration_<deviceType>.json`:

- `Course` — объект вида `{ "<код курса>": { "name": "<ключ локализации или имя>", "function": [...] }, ... }`.
  Ключи объекта (`"0"`, `"1"`, `"3"`, ...) — это и есть значения, которые нужно подставлять как
  `Programm`/`Course` в разделах 1.1/1.2. Поле `name` у каждого курса — либо готовая строка, либо
  ключ вида `@WM_...`, который нужно разворачивать через локализацию (`pack-><key>` в
  `LGAPI_localization_<deviceType>.json`).
- `SmartCourse` — то же самое, но для "умных" курсов; проверяется модулем, если курса нет в `Course`
  (`LGAPI.php:make_start_programm()`).
- Курс "Моя программа" (кастомный, под которую пишутся свои параметры) — это тоже просто один из
  кодов в `Course`/`SmartCourse`, он ничем структурно не отличается от остальных, кроме названия.
  Для конкретной модели его код нужно смотреть в этом же JSON (в коде пример для модели
  F2J7HSR2S — код `3`, см. комментарий в `propertySetHandle()`).

Практически, чтобы получить список курсов для своей машинки:

1. Один раз дернуть любую команду (например кнопку "Старт"/"Стоп" из раздела 1.3, или
   `set_devices()`/`processCycle()` через `cycle_LGsmartthinq.php`) — появятся файлы
   `LGAPI_configuration_*.json` и `LGAPI_localization_*.json`.
2. Открыть `LGAPI_configuration_<deviceType>.json`, пройтись по ключам `Course` (и `SmartCourse`),
   для каждого взять `name`.
3. Если `name` выглядит как `@WM_...` — найти такой же ключ в `pack` внутри
   `LGAPI_localization_<deviceType>.json`, там будет человекочитаемое название на нужном языке
   (`x-language-code`/`x-country-code` из настроек модуля).

Код для справки: `LGAPI.php:915` (`decode_data`, оттуда же видно, как курс резолвится в имя через
`Reference`-тип значения, когда устройство само сообщает текущий выбранный курс при опросе
состояния), `LGAPI.php:1077` (`make_start_programm`), `LGAPI.php:1113` (`pack_course`).

## 3. Какие параметры нужны для своей программы и откуда их брать

Свою ("кастомную") программу можно запустить двумя путями из раздела 1 — `StartCustomProgramm`/
`set_custom_program`/`start_wash($device_id, $course, $params)` с `$params`. Назначение полей:

| Параметр          | Что это                                             |
|-------------------|------------------------------------------------------|
| `Course`          | код курса (см. раздел 2); для своей программы — код "Моя программа" |
| `Wash`            | тип стирки (интенсивность/режим)                      |
| `SpinSpeed`       | скорость отжима                                       |
| `WaterTemp`       | температура воды                                      |
| `RinseOption`     | режим полоскания                                      |
| `Reserve_Time_H`  | отложенный старт, часы                                |
| `Reserve_Time_M`  | отложенный старт, минуты                              |
| `LoadItem`        | тип загрузки/предмета                                 |
| `Option1`         | доп. опция 1 (значение зависит от модели)             |
| `Option2`         | доп. опция 2 (значение зависит от модели)             |
| `SmartCourse`     | код умного курса, если применяется                    |

Откуда брать допустимые значения для каждого параметра — из того же
`LGAPI_configuration_<deviceType>.json` (раздел 2):

1. В `Course->"<код вашей программы>"->function` — список полей, которые реально участвуют в этом
   курсе, и их значения по умолчанию (`value` = имя параметра из таблицы выше, `default` = значение
   по умолчанию). Если какое-то поле отсутствует в `function` для этого курса — его можно не
   передавать (возьмётся дефолт).
2. В `Value-><имя параметра>` — описание допустимых значений:
   - `type: "Enum"` → `option` — объект `{ "<код>": "<подпись>" }`, нужный `<код>` и есть значение,
     которое ставится в параметр; подпись (если это снова ключ `@...`) резолвится через
     `pack` из `LGAPI_localization_<deviceType>.json`, как и для курсов.
   - `type: "Range"` → значение передаётся как число напрямую (границы/шаг смотреть в самом JSON
     под этим ключом — структура не захардкожена в коде модуля, читать как есть).
   - `type: "Bit"`/`"Reference"` — используются модулем только при разборе текущего состояния
     машинки (`decode_data`), для отправки команды не нужны.

Короче: правильный источник значений — конфигурация именно вашей модели, а не числа "на глаз".
Самый быстрый способ её увидеть вживую — включить штатный цикл опроса
(`scripts/cycle_LGsmartthinq.php`) и посмотреть, какие значения он сам записывает в
`lgsmarthinq_values` после запуска обычного (не кастомного) курса руками с фирменного приложения
LG ThinQ — это и есть корректный набор параметров для данной машинки и курса, который можно взять
за основу и поменять нужные поля.

## 4. Где что лежит (шпаргалка по коду)

- `modules/LGsmartthinq/LGAPI.php` — сырой HTTP-клиент LG SmartThinQ (gateway/oauth/monitor/control).
- `modules/LGsmartthinq/LGsmartthinq.class.php` — обвязка модуля Majordomo:
  - `propertySetHandle()` — реакция на связанное свойство (способ 1.1);
  - `start_wash()`, `stop_wash()`, `wake_up_device()`, `power_off_device()`, `set_custom_program()` —
    прямые методы (способ 1.2), их же вызывает UI-кнопка (способ 1.3);
  - `processCycle()` — опрос состояния устройств, вызывается из `scripts/cycle_LGsmartthinq.php`.
- `scripts/cycle_LGsmartthinq.php` — демон: держит токены свежими и раз в `API_REFRESH_PERIOD`
  секунд опрашивает устройства.
- `templates/LGsmartthinq/lgsmarthinq_devices_edit_default.html` +
  `modules/LGsmartthinq/lgsmarthinq_devices_edit.inc.php` — карточка устройства и кнопка "Стирка".

## 5. Режим отладки и логи

В настройках модуля (ссылка «Настройка» над списком устройств) есть галочка **«Режим отладки»** в отдельной форме под основными настройками: она сохраняется
своим запросом (`view_mode=update_debug`) сразу при переключении или кнопкой «Сохранить» и не затрагивает токены и остальные настройки (кнопка «Обновить»
выше заново выполняет вход по Redirected url и может сбросить авторизацию). Выключено — по умолчанию —
модуль **ничего не пишет ни в лог (`debmes`, канал `lgsmarthinq`), ни в консоль демона**; о проблемах с устройством
говорит свойство `ApiError` на вкладке «Данные». Включено — в лог идут решения и ошибки (какая команда ушла и с каким
кодом ответа, почему Start не отправлен, сбои токенов и локализации), в консоль демона — только сообщения про токены и
запуск (и только при запуске из CLI, чтобы не портить страницы админки). Настройка применяется демоном опроса без
перезапуска.

В любом режиме в лог не попадают токены, подписи, заголовки запросов, тела запросов и полные ответы API: на запрос
с кодом ответа, отличным от `0000`, пишется одна строка вида `POST rtiControl Control/Operation/Start -> 0106`, при ошибке — ещё
строка с кодом и первыми 300 символами ответа. Успешные ответы (`0000`) в лог не пишутся. Весь вывод идёт через две функции: `LGAPI::log()` и `LGsmartthinq::debug_log()`;
тест `php modules/LGsmartthinq/tests/run.php` проверяет, что прямых `debmes`/`echo`/`print` в коде больше нет.

## 6. Скорость вкладки «Описание работы»

Справка для типа устройства **собирается заранее** демоном опроса (`scripts/cycle_LGsmartthinq.php`, первый же цикл после запуска) и
лежит готовым HTML в `modules/LGsmartthinq/LGAPI_help_<тип>.json` (в `.gitignore`). Вкладка отдаётся готовой строкой прямо из
`run()` (`LGsmartthinq::help_page_if_requested`, `LGHelp::page`): при открытии читается один файл, не разбираются конфигурация модели и
пакет локализации (539 КБ), не вызывается `admin()` (в нём были сетевые запросы) и **не работает шаблонизатор Majordomo**, который
на слабом железе очень медленно обрабатывает большие страницы. На этой вкладке нет блока «Настройка» над списком: она нужна только на
основных экранах модуля.

Кеш пересобирается сам, если новее него любой из исходников: конфигурация модели, пакет локализации, `LGHelp_ru.json`, `LGHelp.php`.
Если кеша ещё нет (демон не запускался), первое открытие вкладки собирает его само. После обновления модуля демон нужно
перезапустить (он долгоживущий и держит старый код), чтобы он собрал кеш уже новым кодом. Каталог `modules/LGsmartthinq/` должен быть
доступен на запись и демону, и веб-серверу (иначе устаревший кеш будет пересобираться при каждом открытии, но вкладка продолжит работать).
В режиме отладки время выдачи и сборки пишется в лог.

## 7. Консольный клиент официального ThinQ Connect API

`scripts/thinq_connect.php` работает с официальным LG ThinQ Connect API по личному токену (PAT, выдаётся на
https://connect-pat.lgthinq.com; описание API - `modules/LGsmartthinq/openapi.json`). Это отдельная утилита, модуль её не
использует. Токен - в переменной `THINQ_PAT`, не в аргументах:

```
export THINQ_PAT=<токен>
php scripts/thinq_connect.php devices --country=RU          # список устройств
php scripts/thinq_connect.php profile <deviceId> --country=RU
php scripts/thinq_connect.php state   <deviceId> --country=RU
php scripts/thinq_connect.php stop    <deviceId> --country=RU   # start | stop | power-off | wake-up
php scripts/thinq_connect.php control <deviceId> '{"operation":{"washerOperationMode":"STOP"}}' --country=RU
php scripts/thinq_connect.php listen --country=RU               # push и события в реальном времени (MQTT)
```

`listen` регистрирует клиента, выпускает сертификат (закрытый ключ создаётся локально, в LG уходит только CSR), подписывает
устройства на push и на события и печатает сообщения брокера LG строкой на сообщение. Ключ и сертификат лежат в
`--state-dir` (по умолчанию `~/.thinq_connect`, права 0600). Подробности - в шапке скрипта. Если `devices` вернул пустой
список, Connect API ваше устройство не видит (старые модели на прежней платформе ThinQ в него часто не попадают).

## 8. Тесты

Без зависимостей, без Majordomo и без доступа к LG (сеть и БД подменены заглушками в `modules/LGsmartthinq/tests/bootstrap.php`):

```
php modules/LGsmartthinq/tests/run.php            # все
php modules/LGsmartthinq/tests/run.php smart      # только тесты, в названии которых есть "smart"
```

Любое предупреждение или deprecated PHP считается падением теста. Тесты используют конфигурацию модели из
`modules/LGsmartthinq/docs/LGAPI_configuration_201.json`. Покрыто: сборка данных команд по шаблону конфига (в т.ч. умные курсы и флаги),
разбор данных мониторинга, коды ответов LG и повторы, кеш конфигурации и локализации, ожидание пробуждения, скачивание
умного курса, запуск стирки и умного режима, цикл опроса (дубли свойств, `ApiError`, пропавшие устройства), справка.
Для PHP 7.3 (Raspberry) в репозитории нет проверки: код написан без синтаксиса новее PHP 7.0.

