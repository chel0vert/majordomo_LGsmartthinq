<?php
/**
 * Консольный клиент официального LG ThinQ Connect API по личному токену (PAT): список устройств, профиль, состояние,
 * команды управления. Описание API: modules/LGsmartthinq/openapi.json (токен выдаёт https://connect-pat.lgthinq.com).
 *
 *   THINQ_PAT=<токен> php scripts/thinq_connect.php <команда> [аргументы] [--country=RU] [--base-url=...]
 *
 * Команды:
 *   route                           адрес API-сервера для страны (GET /route, токен не нужен)
 *   devices                         список устройств (GET /devices)
 *   profile <deviceId>              профиль устройства: какие свойства и значения можно читать/писать
 *   state   <deviceId>              текущее состояние (GET /devices/{id}/state)
 *   control <deviceId> '<json>'     произвольная команда (POST /devices/{id}/control), тело - JSON по профилю устройства
 *   start|stop|power-off|wake-up <deviceId>
 *                                   команды стиральной машины: operation.washerOperationMode = START|STOP|POWER_OFF|WAKE_UP
 *                                   (допустимые значения - в профиле устройства, `profile`)
 *
 * Push-уведомления и события (получение - по MQTT, как у приложений LG):
 *   listen [<deviceId>...]          получать push и события в реальном времени: регистрирует клиента, выпускает сертификат,
 *                                   подписывает устройства (все из `devices`, если id не заданы) и печатает сообщения брокера
 *                                   LG (AWS IoT MQTT) строкой на сообщение до Ctrl-C или --duration=секунды
 *   push-list | push-subscribe <id> | push-unsubscribe <id>      push-уведомления устройства (конец стирки, ошибки)
 *   event-list | event-subscribe <id> [--hours=1..24] | event-unsubscribe <id>
 *                                   события изменения состояния (подписка на события действует не дольше --hours, по
 *                                   умолчанию 1 час: `listen` продлевает её сам, пока работает)
 *   clients                         клиенты, подписанные на уведомления об добавлении/удалении устройств (GET /push/devices)
 *
 * `listen` хранит закрытый ключ и сертификат клиента в --state-dir (по умолчанию ~/.thinq_connect, файлы с правами 0600) и
 * использует их повторно; ключ нужен брокеру для TLS-соединения и никуда не отправляется (в LG уходит только CSR).
 * Нужны PHP-расширение openssl и доступ на порт 8883 брокера AWS IoT.
 *
 * Параметры:
 *   --country=RU            код страны ISO 3166-1 alpha-2 (или переменная THINQ_COUNTRY)
 *   --base-url=https://api-eic.lgthinq.com
 *                           адрес API; без него берётся из GET /route
 *   --pat-file=путь         файл с токеном (иначе переменная THINQ_PAT); в аргументах токен не передаётся (виден в ps)
 *   --client-id=...         идентификатор клиента (по умолчанию стабильный, из имени хоста)
 *   --location=MAIN         locationName для команд стиральной машины (MAIN/SUB у двухбарабанных)
 *   --conditional           заголовок x-conditional-control: команда выполняется только в допустимом состоянии
 *   --raw                   печатать ответ как есть (без форматирования)
 *   --state-dir=путь        каталог ключа и сертификата MQTT-клиента (listen)
 *   --duration=секунды      сколько слушать (listen); без параметра - до Ctrl-C
 *
 * Токен в вывод не попадает. Коды выхода: 0 - успех; 1 - ошибка запроса; 64 - неверные параметры.
 * Без зависимостей: curl или потоки PHP, PHP 7.0+.
 */

const THINQ_API_KEY = 'v6GFvkweNo7DK7yD3ylIZ9w52aKBU0eJ7wLXkSR3'; # фиксированный ключ из openapi.json, не секрет
const THINQ_ROUTE_URLS = array('https://api-kic.lgthinq.com', 'https://api-aic.lgthinq.com', 'https://api-eic.lgthinq.com');
const THINQ_WASHER_COMMANDS = array('start' => 'START', 'stop' => 'STOP', 'power-off' => 'POWER_OFF', 'wake-up' => 'WAKE_UP');

# ------------------------------------------------------------------ HTTP

/**
 * Один HTTP-запрос. Возвращает array(код, тело, ошибка). curl, если есть, иначе потоки PHP.
 */
function thinq_http($method, $url, $headers, $body = null, $timeout = 30)
{
    $flat = array();
    foreach ($headers as $name => $value) {
        $flat[] = "$name: $value";
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $flat,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
        ));
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        $error = $response === false ? curl_error($ch) : null;
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return array($code, (string)$response, $error);
    }
    $context = stream_context_create(array('http' => array(
        'method' => $method,
        'header' => implode("\r\n", $flat),
        'content' => $body === null ? '' : $body,
        'timeout' => $timeout,
        'ignore_errors' => true,
    )));
    $response = @file_get_contents($url, false, $context);
    $code = 0;
    foreach ((array)($http_response_header ?? array()) as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d+)~', $line, $m)) {
            $code = (int)$m[1];
        }
    }
    return array($code, (string)$response, $response === false ? 'нет ответа (проверьте сеть, allow_url_fopen и openssl)' : null);
}

# ------------------------------------------------------------------ ThinQ Connect API

# x-message-id: 22 символа, url-safe base64 без паддинга от UUID v4 (16 байт), как в openapi.json
function thinq_message_id()
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

# Общие заголовки; $pat = null - без Authorization (GET /route)
function thinq_headers($pat, $country, $client_id, $conditional = false)
{
    $headers = array(
        'x-message-id' => thinq_message_id(),
        'x-country' => strtoupper($country),
        'x-client-id' => $client_id,
        'x-api-key' => THINQ_API_KEY,
        'x-service-phase' => 'OP',
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
    );
    if ($pat !== null) {
        $headers['Authorization'] = 'Bearer ' . $pat;
    }
    if ($conditional) {
        $headers['x-conditional-control'] = 'true';
    }
    return $headers;
}

/**
 * Запрос к API. Возвращает array(данные|null, ошибка|null): данные - содержимое поля response (успех - HTTP 200),
 * ошибка - строка с HTTP-кодом и телом ошибки LG. Токен в ошибку не попадает.
 */
function thinq_request($client, $method, $path, $body = null, $with_pat = true, $conditional = false)
{
    $url = rtrim($client['base_url'], '/') . $path;
    $headers = thinq_headers($with_pat ? $client['pat'] : null, $client['country'], $client['client_id'], $conditional);
    list($code, $response, $error) = call_user_func($client['http'], $method, $url, $headers, $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE), 30);
    if ($error !== null) {
        return array(null, "запрос $method $path не выполнен: $error");
    }
    $data = json_decode($response, true);
    if ($code != 200 || !is_array($data)) {
        $detail = is_array($data) && isset($data['error']) ? json_encode($data['error'], JSON_UNESCAPED_UNICODE) : substr($response, 0, 300);
        return array(null, "$method $path: HTTP $code" . ($detail !== '' ? " $detail" : ''));
    }
    return array($data['response'] ?? array(), null);
}

# Адрес API-сервера: GET /route у любого из региональных шлюзов (по документации адрес зависит от страны)
function thinq_resolve_base_url($country, $client_id, $http)
{
    $last_error = 'нет ответа';
    foreach (THINQ_ROUTE_URLS as $url) {
        list($data, $error) = thinq_request(array('base_url' => $url, 'country' => $country, 'client_id' => $client_id, 'pat' => null, 'http' => $http), 'GET', '/route', null, false);
        if ($data !== null && !empty($data['apiServer'])) {
            return array(rtrim($data['apiServer'], '/'), null);
        }
        $last_error = $error ?? 'в ответе нет apiServer';
    }
    return array(null, "не удалось получить адрес API через /route: $last_error");
}

# Тело команды стиральной машины
function thinq_washer_body($mode, $location)
{
    return array('location' => array('locationName' => $location), 'operation' => array('washerOperationMode' => $mode));
}

# Таблица устройств для консоли
function thinq_devices_table($devices)
{
    $lines = array("deviceId\tdeviceType\tmodelName\talias");
    foreach ($devices as $device) {
        $info = $device['deviceInfo'] ?? array();
        $lines[] = implode("\t", array($device['deviceId'] ?? '?', $info['deviceType'] ?? '?', $info['modelName'] ?? '?', $info['alias'] ?? ''));
    }
    return implode("\n", $lines) . "\n";
}

function thinq_json($data)
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
}

# ------------------------------------------------------------------ MQTT 3.1.1 (минимальный клиент для приёма push)

function mqtt_length($n)
{
    $out = '';
    do {
        $byte = $n % 128;
        $n = intdiv($n, 128);
        $out .= chr($n > 0 ? $byte | 128 : $byte);
    } while ($n > 0);
    return $out;
}

# Запись без предупреждений PHP: false - соединение уже закрыто
function mqtt_send($stream, $data)
{
    return @fwrite($stream, $data) === strlen($data);
}

function mqtt_string($text)
{
    return pack('n', strlen($text)) . $text;
}

function mqtt_packet($first_byte, $payload)
{
    return chr($first_byte) . mqtt_length(strlen($payload)) . $payload;
}

function mqtt_connect_packet($client_id, $keepalive)
{
    return mqtt_packet(0x10, mqtt_string('MQTT') . chr(4) . chr(2) . pack('n', $keepalive) . mqtt_string($client_id)); # clean session
}

function mqtt_subscribe_packet($packet_id, $topics)
{
    $payload = pack('n', $packet_id);
    foreach ($topics as $topic) {
        $payload .= mqtt_string($topic) . chr(1); # QoS 1: брокер подтверждает доставку, мы отвечаем PUBACK
    }
    return mqtt_packet(0x82, $payload);
}

# Ровно $n байт; null - данных нет (таймаут), false - соединение закрыто
function mqtt_read_exact($stream, $n, $wait = 10)
{
    $data = '';
    $deadline = microtime(true) + $wait;
    while (strlen($data) < $n) {
        $chunk = fread($stream, $n - strlen($data));
        if ($chunk === false || $chunk === '') {
            if (feof($stream)) {
                return false;
            }
            if ($data === '' || microtime(true) > $deadline) {
                return $data === '' ? null : false; # пакет оборвался на середине - соединение считаем потерянным
            }
            continue;
        }
        $data .= $chunk;
    }
    return $data;
}

# Один пакет: array(тип, флаги, тело); null - пока ничего нет; false - соединение закрыто
function mqtt_read_packet($stream)
{
    $first = mqtt_read_exact($stream, 1, 1);
    if ($first === null || $first === false) {
        return $first;
    }
    $length = 0;
    $multiplier = 1;
    do {
        $byte = mqtt_read_exact($stream, 1);
        if ($byte === null || $byte === false) {
            return false;
        }
        $length += (ord($byte) & 127) * $multiplier;
        $multiplier *= 128;
    } while ((ord($byte) & 128) && $multiplier <= 128 * 128 * 128 * 128);
    $payload = $length > 0 ? mqtt_read_exact($stream, $length) : '';
    if ($payload === null || $payload === false) {
        return false;
    }
    return array(ord($first) >> 4, ord($first) & 15, $payload);
}

# Тело PUBLISH: array(topic, payload, packet_id|null)
function mqtt_parse_publish($flags, $body)
{
    $topic_length = unpack('n', substr($body, 0, 2))[1];
    $topic = substr($body, 2, $topic_length);
    $offset = 2 + $topic_length;
    $packet_id = null;
    if ((($flags >> 1) & 3) > 0) {
        $packet_id = unpack('n', substr($body, $offset, 2))[1];
        $offset += 2;
    }
    return array($topic, (string)substr($body, $offset), $packet_id);
}

/**
 * Слушает брокер: CONNECT, SUBSCRIBE на $topics, дальше каждое PUBLISH передаётся в $emit("время topic payload").
 * Возвращает array(true|false, сообщение): true - дослушали до $deadline (null - бессрочно); false - ошибка/разрыв.
 */
function thinq_mqtt_listen($stream, $client_id, $topics, $emit, $deadline = null, $keepalive = 60)
{
    stream_set_timeout($stream, 1);
    if (!mqtt_send($stream, mqtt_connect_packet($client_id, $keepalive))) {
        return array(false, 'не удалось отправить CONNECT: соединение закрыто');
    }
    $packet = mqtt_read_packet($stream);
    if (!is_array($packet) || $packet[0] != 2) {
        return array(false, 'брокер не ответил на CONNECT');
    }
    if (ord(substr($packet[2], 1, 1)) != 0) {
        return array(false, 'брокер отклонил подключение, код ' . ord(substr($packet[2], 1, 1)) . ' (сертификат не принят?)');
    }
    if (!mqtt_send($stream, mqtt_subscribe_packet(1, $topics))) {
        return array(false, 'не удалось отправить SUBSCRIBE: соединение закрыто');
    }
    $packet = mqtt_read_packet($stream);
    if (!is_array($packet) || $packet[0] != 9) {
        return array(false, 'брокер не подтвердил подписку');
    }
    foreach (str_split(substr($packet[2], 2)) as $i => $code) {
        if (ord($code) == 0x80) {
            return array(false, 'брокер отклонил подписку на ' . ($topics[$i] ?? '?') . ' (тема не разрешена этому клиенту)');
        }
    }
    $emit(date('c') . ' подписка оформлена: ' . implode(', ', $topics) . "\n");
    $last_sent = microtime(true);
    while ($deadline === null || microtime(true) < $deadline) {
        $packet = mqtt_read_packet($stream);
        if ($packet === false) {
            return array(false, 'соединение с брокером закрыто');
        }
        if ($packet === null) {
            if (microtime(true) - $last_sent > $keepalive / 2) {
                if (!mqtt_send($stream, chr(0xC0) . chr(0))) { # PINGREQ
                    return array(false, 'соединение с брокером закрыто');
                }
                $last_sent = microtime(true);
            }
            continue;
        }
        if ($packet[0] == 3) {
            list($topic, $payload, $packet_id) = mqtt_parse_publish($packet[1], $packet[2]);
            $emit(date('c') . " $topic $payload\n");
            if ($packet_id !== null && !mqtt_send($stream, chr(0x40) . chr(2) . pack('n', $packet_id))) { # PUBACK
                return array(false, 'соединение с брокером закрыто');
            }
        }
    }
    mqtt_send($stream, chr(0xE0) . chr(0)); # DISCONNECT
    return array(true, '');
}

# TLS-соединение с брокером AWS IoT по сертификату клиента (PEM: сертификат и ключ в одном файле)
function thinq_mqtt_connect($server_url, $pem_file)
{
    if (!preg_match('~^(?:mqtts|ssl|tls)://([^:/]+):?(\d*)~', $server_url, $m)) {
        return array(null, "непонятный адрес MQTT-брокера: $server_url");
    }
    $context = stream_context_create(array('ssl' => array('local_cert' => $pem_file, 'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $m[1])));
    $stream = @stream_socket_client('ssl://' . $m[1] . ':' . ($m[2] ?: 8883), $errno, $error, 15, STREAM_CLIENT_CONNECT, $context);
    return $stream ? array($stream, null) : array(null, "не удалось подключиться к брокеру ({$m[1]}): $error ($errno)");
}

# ------------------------------------------------------------------ ключ и сертификат MQTT-клиента

/**
 * Приватный ключ + CSR: array(ключ PEM, CSR для LG одной строкой без BEGIN/END, ошибка). Сам ключ из каталога состояния
 * не уходит никуда: LG получает только CSR.
 */
function thinq_make_key_and_csr($client_id)
{
    if (!function_exists('openssl_pkey_new')) {
        return array(null, null, 'нужно PHP-расширение openssl');
    }
    $key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
    $csr = $key ? openssl_csr_new(array('commonName' => 'lg_thinq'), $key, array('digest_alg' => 'sha512')) : false; # как в SDK LG (pythinqconnect)
    if (!$key || !$csr || !openssl_pkey_export($key, $key_pem) || !openssl_csr_export($csr, $csr_pem)) {
        return array(null, null, 'не удалось создать ключ/CSR средствами openssl: ' . openssl_error_string());
    }
    $csr_body = preg_replace('~\s+~', '', str_replace(array('-----BEGIN CERTIFICATE REQUEST-----', '-----END CERTIFICATE REQUEST-----'), '', $csr_pem)); # одной строкой, как в SDK
    return array($key_pem, $csr_body, null);
}

function thinq_write_secret($file, $content)
{
    $old = umask(0077);
    $written = @file_put_contents($file, $content);
    umask($old);
    @chmod($file, 0600);
    return $written !== false;
}

# ------------------------------------------------------------------ listen

/**
 * Полный цикл приёма push: клиент -> сертификат -> подписки -> MQTT. Возвращает array(код выхода, сообщение об ошибке).
 * $connect($server_url, $pem_file) - подключение к брокеру (подменяется в тестах).
 */
function thinq_listen($client, $device_ids, $options, $state_dir, $emit, $connect = 'thinq_mqtt_connect')
{
    if (!is_dir($state_dir) && !@mkdir($state_dir, 0700, true)) {
        return array(1, "не удалось создать каталог состояния $state_dir (укажите --state-dir)");
    }
    @chmod($state_dir, 0700);
    $base = rtrim($state_dir, '/') . '/' . preg_replace('~[^A-Za-z0-9_.-]~', '_', $client['client_id']); # у каждого client-id свои ключ и темы
    $pem_file = "$base.pem"; # сертификат и ключ в одном файле
    $topics_file = "$base.topics.json";

    # 1. регистрация клиента (повторная регистрация LG допустима) и сертификат
    list(, $error) = thinq_request($client, 'POST', '/client', array('body' => array('type' => 'MQTT', 'service-code' => 'SVC202', 'device-type' => '607', 'allowExist' => true)));
    if ($error !== null) {
        return array(1, "регистрация клиента: $error");
    }
    $topics = is_readable($topics_file) ? json_decode((string)file_get_contents($topics_file), true) : null;
    if (!is_readable($pem_file) || !is_array($topics) || !$topics) {
        list($key_pem, $csr, $error) = thinq_make_key_and_csr($client['client_id']);
        if ($error !== null) {
            return array(1, $error);
        }
        list($data, $error) = thinq_request($client, 'POST', '/client/certificate', array('body' => array('service-code' => 'SVC202', 'csr' => $csr)));
        $certificate = $data['result']['certificatePem'] ?? null;
        $topics = $data['result']['subscriptions'] ?? null;
        if ($error !== null || !$certificate || !is_array($topics) || !$topics) {
            return array(1, 'выпуск сертификата: ' . ($error ?? 'в ответе нет certificatePem/subscriptions'));
        }
        if (!thinq_write_secret($pem_file, $certificate . "\n" . $key_pem) || !thinq_write_secret($topics_file, json_encode($topics))) {
            return array(1, "не удалось записать ключ и сертификат в $state_dir");
        }
    }

    # 2. адрес брокера и подписки
    $mqtt_server = thinq_route($client)['mqttServer'] ?? null;
    if (!$mqtt_server) {
        return array(1, 'GET /route не вернул mqttServer');
    }
    if (!$device_ids) {
        list($devices, $error) = thinq_request($client, 'GET', '/devices');
        if ($error !== null) {
            return array(1, $error);
        }
        foreach ($devices as $device) {
            $device_ids[] = $device['deviceId'];
        }
    }
    $hours = max(1, min(24, (int)($options['hours'] ?? 24)));
    list(, $error) = thinq_request($client, 'POST', '/push/devices'); # добавление/удаление устройств в аккаунте
    $emit(($error === null ? 'подписка на добавление/удаление устройств оформлена' : "подписка на добавление/удаление устройств: $error") . "\n");
    foreach ($device_ids as $device_id) {
        list(, $error_push) = thinq_request($client, 'POST', "/push/$device_id/subscribe");
        list(, $error_event) = thinq_request($client, 'POST', "/event/$device_id/subscribe", array('expire' => array('unit' => 'HOUR', 'timer' => $hours)));
        $emit("$device_id: push " . ($error_push ?? 'подписан') . ', события ' . ($error_event ?? "подписан на $hours ч") . "\n");
    }
    if (!$device_ids) {
        $emit("устройств в аккаунте нет: слушаю только уведомления об изменении списка устройств\n");
    }

    # 3. MQTT
    list($stream, $error) = call_user_func($connect, $mqtt_server, $pem_file);
    if ($stream === null) {
        return array(1, $error);
    }
    $deadline = isset($options['duration']) ? microtime(true) + (int)$options['duration'] : null;
    list($ok, $message) = thinq_mqtt_listen($stream, $client['client_id'], array_slice($topics, 0, 1), $emit, $deadline); # как SDK: первая тема
    fclose($stream);
    return $ok ? array(0, '') : array(1, $message);
}

# GET /route (без токена): array(apiServer, mqttServer, webSocketServer) или array()
function thinq_route($client)
{
    list($data) = thinq_request($client, 'GET', '/route', null, false);
    return is_array($data) ? $data : array();
}

# ------------------------------------------------------------------ запуск

/**
 * Разбор аргументов: array(позиционные, опции). Опция --имя[=значение], значение по умолчанию '1'.
 */
function thinq_parse_args($args)
{
    $positional = array();
    $options = array();
    foreach ($args as $arg) {
        if (preg_match('~^--([a-z-]+)(?:=(.*))?$~', $arg, $m)) {
            $options[$m[1]] = $m[2] ?? '1';
        } else {
            $positional[] = $arg;
        }
    }
    return array($positional, $options);
}

/**
 * Выполнение команды. Возвращает array(код выхода, вывод, сообщение об ошибке). Ничего не печатает и не читает из
 * окружения само - всё передаётся параметрами (так проще проверять).
 */
function thinq_run($argv, $env, $http = 'thinq_http', $emit = null, $connect = 'thinq_mqtt_connect')
{
    $buffer = '';
    $emit = $emit ?: function ($text) use (&$buffer) {
        $buffer .= $text;
    };
    list($positional, $options) = thinq_parse_args(array_slice($argv, 1));
    $command = $positional[0] ?? '';
    $known = array_merge(array('route', 'devices', 'profile', 'state', 'control', 'listen', 'clients', 'push-list', 'push-subscribe', 'push-unsubscribe', 'event-list', 'event-subscribe', 'event-unsubscribe'), array_keys(THINQ_WASHER_COMMANDS));
    if (!in_array($command, $known, true)) {
        return array(64, '', 'команда: ' . implode(' | ', $known) . " (описание - в начале scripts/thinq_connect.php)");
    }
    $country = strtoupper($options['country'] ?? ($env['THINQ_COUNTRY'] ?? ''));
    if (!preg_match('~^[A-Z]{2}$~', $country)) {
        return array(64, '', 'укажите код страны: --country=RU');
    }
    #$client_id = $options['client-id'] ?? ('majordomo-lgsmartthinq-' . substr(md5(php_uname('n')), 0, 12));
    $client_id = "JSHAFKAJHSGDFKJAHSDGFKJAHSDGFKJASHDGF";

    $base_url = $options['base-url'] ?? null;
    if ($base_url === null) {
        list($base_url, $error) = thinq_resolve_base_url($country, $client_id, $http);
        if ($base_url === null) {
            return array(1, '', $error . "\nукажите адрес вручную: --base-url=https://api-eic.lgthinq.com");
        }
    }
    if ($command === 'route') {
        return array(0, "$base_url\n", '');
    }

    $pat = isset($options['pat-file']) ? trim((string)@file_get_contents($options['pat-file'])) : trim((string)($env['THINQ_PAT'] ?? ''));
    if ($pat === '') {
        return array(64, '', 'нет токена: переменная окружения THINQ_PAT или --pat-file=путь (токен выдаёт https://connect-pat.lgthinq.com)');
    }
    $client = array('base_url' => $base_url, 'country' => $country, 'client_id' => $client_id, 'pat' => $pat, 'http' => $http);
    $raw = isset($options['raw']);

    if ($command === 'devices') {
        list($data, $error) = thinq_request($client, 'GET', '/devices');
        return $data === null ? array(1, '', $error) : array(0, $raw ? thinq_json($data) : thinq_devices_table($data), '');
    }
    if ($command === 'clients' || $command === 'push-list' || $command === 'event-list') {
        $paths = array('clients' => '/push/devices', 'push-list' => '/push', 'event-list' => '/event');
        list($data, $error) = thinq_request($client, 'GET', $paths[$command]);
        return $data === null ? array(1, '', $error) : array(0, thinq_json($data), '');
    }
    if ($command === 'listen') {
        $ids = array_slice($positional, 1);
        foreach ($ids as $id) {
            if (!preg_match('~^[A-Za-z0-9_-]+$~', $id)) {
                return array(64, '', 'неверный deviceId: ' . $id);
            }
        }
        $home = $env['HOME'] ?? sys_get_temp_dir();
        list($code, $error) = thinq_listen($client, $ids, $options, $options['state-dir'] ?? ($home . '/.thinq_connect'), $emit, $connect);
        return array($code, $buffer, $error);
    }

    $device_id = $positional[1] ?? '';
    if (!preg_match('~^[A-Za-z0-9_-]+$~', $device_id)) {
        return array(64, '', "команде $command нужен deviceId вторым аргументом (его даёт `devices`)");
    }
    $path = '/devices/' . $device_id;
    if (in_array($command, array('push-subscribe', 'push-unsubscribe', 'event-subscribe', 'event-unsubscribe'), true)) {
        list($kind, $action) = explode('-', $command);
        $hours = max(1, min(24, (int)($options['hours'] ?? 1)));
        $body = $kind === 'event' && $action === 'subscribe' ? array('expire' => array('unit' => 'HOUR', 'timer' => $hours)) : null;
        list($data, $error) = thinq_request($client, $action === 'subscribe' ? 'POST' : 'DELETE', "/$kind/$device_id/$action", $body);
        return $data === null ? array(1, '', $error) : array(0, "готово: $command $device_id\n", '');
    }
    if ($command === 'profile' || $command === 'state') {
        list($data, $error) = thinq_request($client, 'GET', "$path/$command");
        return $data === null ? array(1, '', $error) : array(0, thinq_json($data), '');
    }

    if ($command === 'control') {
        $body = json_decode($positional[2] ?? '', true);
        if (!is_array($body) || !$body) {
            return array(64, '', "тело команды - JSON-объект по профилю устройства, например: control $device_id '{\"operation\":{\"washerOperationMode\":\"STOP\"}}'");
        }
    } else {
        $body = thinq_washer_body(THINQ_WASHER_COMMANDS[$command], $options['location'] ?? 'MAIN');
    }
    list($data, $error) = thinq_request($client, 'POST', "$path/control", $body, true, isset($options['conditional']));
    if ($data === null) {
        return array(1, '', $error);
    }
    return array(0, 'команда принята: ' . json_encode($body, JSON_UNESCAPED_UNICODE) . "\n" . ($data ? thinq_json($data) : ''), '');
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    list($code, $output, $error) = thinq_run($argv, getenv(), 'thinq_http', function ($text) {
        echo $text;
        flush();
    });
    if ($output !== '') {
        echo $output;
    }
    if ($error !== '') {
        fwrite(STDERR, $error . "\n");
    }
    exit($code);
}
