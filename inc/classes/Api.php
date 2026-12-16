<?php
namespace Core2;

require_once("HttpException.php");

use BadMethodCallException;
use Exception;
use ModAdminApi;

class Api extends Acl
{

    /**
     * свойства текущего запроса
     * @var array
     */
    private static array $route = [];

    /**
     * параметры запроса
     * @param array $route
     */
    public function __construct(array $route) {
        parent::__construct();
        self::$route = $route;
    }


    /**
     * @return mixed
     * @throws Exception
     */
    public function dispatchApi(): mixed {

        $module = self::$route['api'];
        $action = self::$route['action'];

        try {
            if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && ! empty(self::$route['query'])) {
                //возможно это удаление из браузера
                parse_str(self::$route['query'], $query);

                if ( ! empty($query['table']) &&
                     ! empty($query['field']) &&
                     ! empty($query['value']) &&
                    str_starts_with($query['table'], 'mod_')
                ) {
                    //удаляют запись из таблицы
                    $route           = self::$route;
                    $route['params'] = [
                        '_resource' => key($route['params']),
                        '_table'    => $query['table'],
                        '_field'    => $query['field'],
                        '_value'    => $query['value'],
                    ];
                    $route['query']  = '';
                    Registry::set('route', $route);

                    require_once 'core2/mod/admin/ModAdminApi.php';
                    $coreController = new ModAdminApi();
                    $out            = $coreController->action_index();

                    if (is_array($out)) {
                        $out = json_encode($out);
                    }

                    return $out;
                }
            }
            Registry::set('context', array($module, $action));

            if ($module == 'admin') {
                parse_str(self::$route['query'], $query);

                require_once 'core2/mod/admin/ModAdminApi.php';
                $coreController = new ModAdminApi();
                $action         = "action_" . $action;

                if (method_exists($coreController, $action)) {
                    if ( ! empty($query['table']) &&
                         ! empty($query['field']) &&
                         ! empty($query['value']) &&
                         str_starts_with($query['table'], 'core_')
                    ) {
                        //удаляют запись из интерфейса модуля Админ
                        $route = self::$route;
                        $route['params'] = [
                            '_resource' => key($route['params']),
                            '_table'    => $query['table'],
                            '_field'    => $query['field'],
                            '_value'    => $query['value'],
                        ];
                        $route['query'] = '';
                        Registry::set('route', $route);
                        $coreController = new ModAdminApi(); //в контролер будет передан новый роутинг
                    }
                    $out = $coreController->$action();

                    if (is_array($out)) {
                        $out = json_encode($out);
                    }

                    return $out;
                } else {
                    $msg = sprintf($this->translate->tr("Метод %s не существует"), $action);
                    throw new BadMethodCallException($msg, 404);
                }
            }

            $this->checkModule($module, $action);

            $location      = $this->getModuleLocation($module);
            $modController = "Mod" . ucfirst(strtolower($module)) . "Api";
            $this->requireController($location, $modController);

            $modController = new $modController();
            $action        = "action_" . $action;

            if (method_exists($modController, $action)) {
                $out = $modController->$action();
                if (is_array($out)) {
                    $out = json_encode($out);
                }
                return $out;
            } else {
                $msg = sprintf($this->translate->tr("Метод %s не существует"), $action);
                throw new BadMethodCallException($msg, 404);
            }

        } catch (HttpException $e) {
            return Error::catchJsonException([
                'msg'  => $e->getMessage(),
                'code' => $e->getErrorCode(),
            ], $e->getCode() ?: 500);

        }
    }

    /**
     * Публичные endpoint
     * @return mixed
     * @throws Exception
     */
    public function dispatchApiPublic(): mixed {
        $module = self::$route['api'];
        $action = self::$route['action'];

        try {
            Registry::set('context', array($module, $action));
            $this->checkModule($module, "index", false);

            $location      = $this->getModuleLocation($module);
            $modController = "Mod" . ucfirst(strtolower($module)) . "Api";
            $constName = $modController . '::PUBLIC';
            $this->requireController($location, $modController);
            if (!defined($constName) || !is_array($modController::PUBLIC) || !in_array($action, $modController::PUBLIC)) {
                //контроллер сам определяет какие action_ отдавать без авторизации
                return $this->getUnauthorized($location);
            }
            $modController = new $modController();

            $action        = "action_" . $action;
            if (method_exists($modController, $action)) {
                return $modController->$action();

            } else {
                $msg = sprintf($this->translate->tr("Метод %s не существует"), $action);
                throw new BadMethodCallException($msg, 404);
            }

        } catch (HttpException $e) {
            return Error::catchJsonException([
                'msg'  => $e->getMessage(),
                'code' => $e->getErrorCode(),
            ], $e->getCode() ?: 500);

        }
    }

    private function getUnauthorized(string $location): string {
        header('HTTP/1.1 401 Unauthorized');
        $registry = Registry::getInstance();
        if ($registry->isRegistered('core_config')) {
            $core_config = $registry->get('core_config');
            if ($core_config->auth && $core_config->auth->scheme == 'basic') {
                header("WWW-Authenticate: Basic realm={$core_config->auth->basic->realm}, charset=\"UTF-8\"");
            }
        }
        return '';
    }

    /**
     * Проверка наличия и целостности файла контроллера
     *
     * @param $location - путь до файла
     * @param $apiController - название файла контроллера
     *
     * @throws Exception
     */
    private function requireController(string $location, string $apiController): void {

        $controller_path = $location . "/" . $apiController . ".php";
        if (!file_exists($controller_path)) {
            $msg = sprintf($this->translate->tr("Модуль %s не найден"), $apiController);
            throw new Exception($msg, 404);
        }
        $autoload = $location . "/vendor/autoload.php";
        if (file_exists($autoload)) { //подключаем автозагрузку если есть
            require_once $autoload;
        }
        require_once $controller_path; // подлючаем контроллер

        if ( ! is_subclass_of($apiController, "CommonApi")) {
            $msg = sprintf($this->translate->tr("Класс %s не наследует CommonApi"), $apiController);
            throw new Exception($msg, 500);
        }

        if ( ! class_exists($apiController)) {
            $msg = sprintf($this->translate->tr("Модуль %s сломан"), $location);
            throw new Exception($msg, 500);
        }
    }


    /**
     * проверка модуля на доступность
     * @param $module
     * @param $action
     * @return void
     * @throws Exception
     */
    public function checkModule($module, $action, $withAcl = true): void {
        if ($action == 'index') {
            $_GET['action'] = "index";

            if ( ! $this->isModuleActive($module)) {
                $msg = sprintf($this->translate->tr("Модуль %s не существует"), $module);
                throw new Exception($msg, 404);
            }

            if ($withAcl && ! $this->checkAcl($module)) {
                $msg = $this->translate->tr("Доступ закрыт!");
                throw new Exception($msg, 403);
            }
        }
        else {
            $submodule_id = $module . '_' . $action;
            if ( ! $this->isModuleActive($submodule_id)) {
                $msg = sprintf($this->translate->tr("Субмодуль %s не существует"), $action);
                throw new Exception($msg, 404);
            }
            $mods = $this->getSubModule($submodule_id);

            if ($module == 'auth') {
                //API вызовы в модуль auth нельзя проверить на доступ
                return;
            }

            //TODO перенести проверку субмодуля в контроллер модуля
            if ($mods['sm_id'] && $withAcl && ! $this->checkAcl($submodule_id)) {
                $msg = $this->translate->tr("Доступ закрыт!");
                throw new Exception($msg, 403);
            }
        }
    }
}