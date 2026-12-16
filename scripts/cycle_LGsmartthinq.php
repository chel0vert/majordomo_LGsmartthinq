<?php
chdir(dirname(__FILE__) . '/../');
include_once("./config.php");
include_once("./lib/loader.php");
include_once("./lib/threads.php");
set_time_limit(0);
// connecting to database
$db = new mysql(DB_HOST, '', DB_USER, DB_PASSWORD, DB_NAME);
include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");
$ctl = new control_modules();
include_once(DIR_MODULES . 'LGsmartthinq/LGsmartthinq.class.php');
include_once(DIR_MODULES . 'LGsmartthinq/LGAPI.php');
$LGsmartthinq_module = new LGsmartthinq();
$module_config = $LGsmartthinq_module->getConfig();
$redirected_url = $module_config['API_REDIRECTED_URL'];
$api = new LGAPI($module_config['API_COUNTRY'], $module_config['API_LANGUAGE']);
$api->set_debug(!empty($module_config['API_DEBUG']));
$api->set_api_property('access_token', $LGsmartthinq_module->config['API_ACCESS_TOKEN']);
$api->set_api_property('refresh_token', $LGsmartthinq_module->config['API_REFRESH_TOKEN']);
$api->set_api_property('user_number', $LGsmartthinq_module->config['API_USER_NUMBER']);
$api->set_api_property('redirected_url', $LGsmartthinq_module->config['API_REDIRECTED_URL']);

$access_token = $api->get_access_token();
$refresh_token = $api->get_refresh_token();

if (!$refresh_token) {
    $LGsmartthinq_module->debug_log("Получаю токены по redirected url", true);
    $api->parse_redirected_url($redirected_url);
    $api->login();
    $refresh_token = $api->get_refresh_token();
    if ($refresh_token) {
        $LGsmartthinq_module->debug_log("Refresh-токен сохранён в настройках модуля", true);
        $LGsmartthinq_module->config['API_REFRESH_TOKEN'] = $refresh_token;
        $LGsmartthinq_module->saveConfig();
    }
    $access_token = $api->get_access_token();
    if ($access_token) {
        $LGsmartthinq_module->debug_log("Access-токен сохранён в настройках модуля", true);
        $LGsmartthinq_module->config['API_ACCESS_TOKEN'] = $access_token;
        $LGsmartthinq_module->saveConfig();
    }
}

if ($refresh_token && !$access_token) {
    $LGsmartthinq_module->debug_log("Обновляю access-токен", true);
    $api->update_access_token();
    $LGsmartthinq_module->config['API_ACCESS_TOKEN'] = $api->get_access_token();
    $LGsmartthinq_module->saveConfig();
}

$access_token = $api->get_access_token();
$refresh_token = $api->get_refresh_token();
if (!$access_token || !$refresh_token) {
    $LGsmartthinq_module->debug_log("Нет " . ($access_token ? "" : "access-токена ") . ($refresh_token ? "" : "refresh-токена ") . "- демон опроса завершается", true);
    exit;
}
$LGsmartthinq_module->debug_log("Токены в порядке, демон опроса запущен (" . basename(__FILE__) . ")", true);
$latest_check = 0;
$expire = $LGsmartthinq_module->config['API_ACCESS_TOKEN_EXPIRE'];
if (!$expire) {
    $expire = 3600;
    $LGsmartthinq_module->config['API_ACCESS_TOKEN_EXPIRE'] = $expire;
    $LGsmartthinq_module->saveConfig();
}

while (1) {

    $module_config = $LGsmartthinq_module->getConfig();
    $api->set_debug(!empty($module_config['API_DEBUG'])); # настройка меняется без перезапуска демона
    $checkEvery = $module_config['API_REFRESH_PERIOD'];

    if ($checkEvery <= 0) {
        $checkEvery = 60;
    }

    setGlobal((str_replace('.php', '', basename(__FILE__))) . 'Run', time(), 1);
    if ((time() - $latest_check) > $checkEvery) {
        $latest_check = time();
        $last_access_token_update = $LGsmartthinq_module->config['API_ACCESS_TOKEN_TIMESTAMP'];
        if (($latest_check - $last_access_token_update) > $expire || !$api->get_access_token() || $api->get_api_error()) {
            $api->update_access_token();
            $refresh_token = $api->get_refresh_token();
            $access_token = $api->get_access_token();
            if (!$access_token) {
                $LGsmartthinq_module->debug_log("Не удалось обновить access-токен: " . substr((string)$api->get_api_error(), 0, 300), true);
            }
            if (!$refresh_token){
                $LGsmartthinq_module->debug_log("Нет refresh-токена: " . substr((string)$api->get_api_error(), 0, 300), true);
            }
            if ($access_token && $refresh_token) {
                $LGsmartthinq_module->config['API_ACCESS_TOKEN'] = $access_token;
                $LGsmartthinq_module->config['API_ACCESS_TOKEN_TIMESTAMP'] = $latest_check;
                $LGsmartthinq_module->config['API_REFRESH_TOKEN'] = $refresh_token;
                $LGsmartthinq_module->config['API_SESSION_ID'] = $api->get_session_id();
                $LGsmartthinq_module->saveConfig();
            }
        }
        $LGsmartthinq_module->processCycle();
    }

    if (file_exists('./reboot') || IsSet($_GET['onetime'])) {
        $db->Disconnect();
        exit;
    }
    sleep($checkEvery);
}
$LGsmartthinq_module->debug_log("Неожиданное завершение цикла: " . basename(__FILE__));
