<?php
namespace Core2;

require_once DOC_ROOT . "/core2/inc/classes/Common.php";

/**
 * Управление миграциями модулей без изменения версии модуля.
 */
class ModuleMigrations extends \Common {

    private array $loadedClasses = [];


    /**
     * Создаёт объект управления миграциями и проверяет наличие таблицы учёта.
     */
    public function __construct() {
        parent::__construct();
        $this->ensureTable();
    }


    /**
     * Создаёт таблицу учёта применённых миграций, если она ещё не существует.
     *
     * @return void
     */
    private function ensureTable(): void {

        $this->db->query("
            CREATE TABLE IF NOT EXISTS `core_modules_migrations` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `module_id` varchar(60) NOT NULL DEFAULT '',
                `version` varchar(10) NOT NULL DEFAULT '',
                `migration` varchar(255) NOT NULL DEFAULT '',
                `date_created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `date_modify` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `module_id_migration` (`module_id`, `migration`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }


    /**
     * Возвращает запись модуля из core_modules.
     *
     * Для встроенного модуля admin запись формируется синтетически:
     * версия берётся из core2/conf.ini (core_config->version).
     *
     * @param string $module_id Идентификатор модуля
     * @return array
     * @throws \Exception Модуль не установлен
     */
    private function getModuleRow(string $module_id): array {

        $module_id = strtolower($module_id);
        if ($module_id === 'admin') {
            $core_config = Registry::isRegistered('core_config')
                ? Registry::get('core_config')
                : null;
            $version = ! empty($core_config->version) ? (string)$core_config->version : '0.0.0';

            return [
                'module_id' => 'admin',
                'version'   => $version,
                'is_system' => 'Y',
                'visible'   => 'Y',
            ];
        }

        $row = $this->db->fetchRow("
            SELECT module_id,
                   version,
                   is_system,
                   visible
            FROM core_modules
            WHERE module_id = ?
        ", $module_id);

        if (empty($row)) {
            throw new \Exception("Модуль '{$module_id}' не установлен");
        }
        if ($row['visible'] !== 'Y') {
            throw new \Exception("Модуль '{$module_id}' не активен");
        }

        $row['module_id'] = $module_id;

        return $row;
    }


    /**
     * Возвращает путь к директории миграций модуля.
     *
     * Для встроенного модуля admin используется core2/mod/admin/install/migrations.
     * Отсутствие директории допустимо — миграций просто нет.
     *
     * @param string $module_id Идентификатор модуля
     * @return string
     * @throws \Exception Директория модуля не найдена
     */
    private function getMigrationsDir(string $module_id): string {

        $module_id = strtolower($module_id);
        if ($module_id === 'admin') {
            $location = DOC_ROOT . 'core2/mod/admin';
        } else {
            $location = $this->getModuleLocation($module_id);
            if ( ! $location) {
                throw new \Exception("Не найдена директория модуля '{$module_id}'");
            }
        }

        return rtrim($location, '/\\') . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'migrations';
    }


    /**
     * Находит файлы миграций модуля и сортирует их по дате и времени из имени файла.
     *
     * Имя файла должно иметь формат YYYY-MM-DD_HHMMSS_<имя>.php.
     *
     * @param string $module_id Идентификатор модуля
     * @return array Список миграций, ключ — идентификатор миграции (имя файла без .php)
     * @throws \Exception
     */
    private function discover(string $module_id): array {

        $dir = $this->getMigrationsDir($module_id);
        if ( ! is_dir($dir)) {
            return [];
        }

        $list = [];
        foreach (scandir($dir) as $name) {
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if ( ! is_file($path)) {
                continue;
            }
            if ( ! preg_match('/^(\d{4}-\d{2}-\d{2}_\d{6})_(.+)\.php$/i', $name, $match)) {
                continue;
            }

            $id        = substr($name, 0, -4);
            $timestamp = preg_replace('/\D/', '', $match[1]);
            $list[]    = [
                'id'        => $id,
                'timestamp' => $timestamp,
                'path'      => $path,
                'name'      => $name,
            ];
        }

        usort($list, static function (array $a, array $b): int {
            return [$a['timestamp'], $a['id']] <=> [$b['timestamp'], $b['id']];
        });

        $migrations = [];
        foreach ($list as $item) {
            $migrations[$item['id']] = [
                'path'      => $item['path'],
                'timestamp' => $item['timestamp'],
                'name'      => $item['name'],
            ];
        }

        return $migrations;
    }


    /**
     * Возвращает список применённых миграций модуля.
     *
     * @param string $module_id Идентификатор модуля
     * @return array Идентификаторы миграций в порядке применения
     */
    private function getApplied(string $module_id): array {

        return $this->modAdmin->dataModulesMigrations->getApplied($module_id);
    }


    /**
     * Загружает файл миграции и возвращает объект анонимного класса-наследника \Common.
     *
     * Класс миграции должен иметь публичные методы up() и down().
     *
     * @param string $path Путь к файлу миграции
     * @return \Common
     * @throws \Exception Некорректный класс миграции
     */
    private function loadMigration(string $path): \Common {

        if (isset($this->loadedClasses[$path])) {
            return $this->loadedClasses[$path];
        }

        $migration = require $path;

        if ( ! $migration instanceof \Common) {
            throw new \Exception("Файл миграции должен возвращать анонимный класс — наследник \\Common (core2/inc/classes/Common.php): {$path}");
        }

        foreach (['up', 'down'] as $method) {
            if ( ! method_exists($migration, $method)) {
                throw new \Exception("У класса миграции отсутствует метод {$method}: {$path}");
            }

            $reflection = new \ReflectionMethod($migration, $method);
            if ( ! $reflection->isPublic()) {
                throw new \Exception("Метод {$method} миграции должен быть публичным: {$path}");
            }
        }

        $this->loadedClasses[$path] = $migration;

        return $migration;
    }


    /**
     * Выполняет метод миграции (up или down).
     *
     * @param string $module_id    Идентификатор модуля
     * @param string $migration_id Идентификатор миграции
     * @param string $direction    Направление: up или down
     * @param array  $file         Описание файла миграции
     * @return void
     * @throws \Exception
     */
    private function executeMigration(string $module_id, string $migration_id, string $direction, array $file): void {

        $migration = $this->loadMigration($file['path']);
        $migration->{$direction}();
    }


    /**
     * Возвращает статус миграций для одного модуля или для всех модулей с миграциями.
     *
     * @param string $module_id Идентификатор модуля; пустая строка — все модули
     * @return array
     * @throws \Exception
     */
    public function getStatus(string $module_id = ''): array {

        if ($module_id !== '') {
            return [$this->getModuleStatus(strtolower($module_id))];
        }

        $module_ids = array_column(
            $this->db->fetchAll("SELECT module_id FROM core_modules WHERE visible = 'Y' ORDER BY module_id"),
            'module_id'
        );
        if ( ! in_array('admin', $module_ids, true)) {
            $module_ids[] = 'admin';
        }

        $result = [];
        foreach ($module_ids as $module_id) {
            $status = $this->getModuleStatus($module_id);
            if ( ! empty($status['items'])) {
                $result[] = $status;
            }
        }

        return $result;
    }


    /**
     * Формирует статус миграций конкретного модуля.
     *
     * @param string $module_id Идентификатор модуля
     * @return array
     * @throws \Exception
     */
    private function getModuleStatus(string $module_id): array {

        $module_id = strtolower($module_id);
        $module_row = $this->getModuleRow($module_id);
        $migrations = $this->discover($module_id);
        $applied    = $this->getApplied($module_id);
        $items      = [];

        foreach ($migrations as $id => $file) {
            $items[] = [
                'id'      => $id,
                'applied' => in_array($id, $applied, true),
            ];
        }

        foreach ($applied as $id) {
            if ( ! isset($migrations[$id])) {
                $items[] = [
                    'id'      => $id,
                    'applied' => true,
                ];
            }
        }

        return [
            'module_id' => $module_row['module_id'],
            'version'   => $module_row['version'],
            'items'     => $items,
        ];
    }


    /**
     * Применяет все неприменённые миграции модуля или одну указанную миграцию.
     *
     * @param string $module_id Идентификатор модуля
     * @param string $migration Идентификатор конкретной миграции; пустая строка — все неприменённые
     * @return array Строки лога выполнения
     * @throws \Exception Ошибка проверки или выполнения миграции
     */
    public function apply(string $module_id, string $migration = ''): array {

        $module_id  = strtolower($module_id);
        $module_row = $this->getModuleRow($module_id);
        $migrations = $this->discover($module_id);
        $applied    = $this->getApplied($module_id);

        $pending = [];
        foreach (array_keys($migrations) as $id) {
            if ( ! in_array($id, $applied, true)) {
                $pending[] = $id;
            }
        }

        if ($migration !== '') {
            if ( ! isset($migrations[$migration])) {
                throw new \Exception("Миграция '{$migration}' не найдена в модуле '{$module_id}'");
            }
            if (in_array($migration, $applied, true)) {
                throw new \Exception("Миграция '{$migration}' уже применена");
            }

            $position = array_search($migration, $pending, true);
            if ($position === false) {
                throw new \Exception("Миграция '{$migration}' не найдена среди неприменённых");
            }
            if ($position > 0) {
                $before = array_slice($pending, 0, $position);
                throw new \Exception("Сначала примените предыдущие миграции: " . implode(', ', $before));
            }

            $pending = [$migration];
        }

        if (empty($pending)) {
            return ['Неприменённых миграций нет.'];
        }

        $log = [];

        foreach ($pending as $id) {
            $this->executeMigration($module_id, $id, 'up', $migrations[$id]);

            $this->modAdmin->dataModulesMigrations->addMigration($module_id, (string)$module_row['version'], $id);

            $log[] = "Применена миграция {$module_id}: {$id}";
        }

        return $log;
    }


    /**
     * Откатывает последнюю применённую миграцию модуля или указанную последнюю миграцию.
     *
     * @param string $module_id Идентификатор модуля
     * @param string $migration Идентификатор миграции; пустая строка — последняя применённая
     * @return array Строки лога выполнения
     * @throws \Exception Ошибка проверки или выполнения отката
     */
    public function rollback(string $module_id, string $migration = ''): array {

        $module_id = strtolower($module_id);
        $this->getModuleRow($module_id);
        $migrations = $this->discover($module_id);
        $applied    = $this->getApplied($module_id);

        if (empty($applied)) {
            return ['Применённых миграций нет.'];
        }

        if ($migration === '') {
            $migration = end($applied);
        }
        if ( ! in_array($migration, $applied, true)) {
            throw new \Exception("Миграция '{$migration}' не применена для модуля '{$module_id}'");
        }

        $last = end($applied);
        if ($last !== $migration) {
            $position = array_search($migration, $applied, true);
            $after    = array_slice($applied, $position + 1);
            throw new \Exception("Сначала откатите более поздние миграции: " . implode(', ', $after));
        }

        if ( ! isset($migrations[$migration])) {
            throw new \Exception("Файл миграции '{$migration}' не найден в модуле '{$module_id}'");
        }

        $this->executeMigration($module_id, $migration, 'down', $migrations[$migration]);

        $this->modAdmin->dataModulesMigrations->deleteMigration($module_id, $migration);

        return ["Откат миграции {$module_id}: {$migration}"];
    }
}
