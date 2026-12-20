<?php
namespace Core2;

require_once DOC_ROOT . "/core2/inc/classes/Common.php";

/**
 * Управление миграциями модулей без изменения версии модуля.
 */
class ModuleMigrations extends \Common {

    private const TABLE = 'core_module_migrations';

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
            CREATE TABLE IF NOT EXISTS `core_module_migrations` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `module_id` varchar(60) NOT NULL DEFAULT '',
                `version` varchar(10) NOT NULL DEFAULT '',
                `migration` varchar(255) NOT NULL DEFAULT '',
                `lastuser` int unsigned DEFAULT NULL,
                `date_created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `date_modify` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `module_id_migration` (`module_id`, `migration`),
                CONSTRAINT `fk1_core_module_migrations_module_id` FOREIGN KEY (`module_id`) REFERENCES `core_modules` (`module_id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }


    /**
     * Возвращает запись модуля из core_modules.
     *
     * @param string $module_id Идентификатор модуля
     * @return array
     * @throws \Exception Модуль не установлен
     */
    private function getModuleRow(string $module_id): array {
        $row = $this->db->fetchRow("
            SELECT module_id,
                   version,
                   is_system
            FROM core_modules
            WHERE module_id = ?
        ", $module_id);

        if (empty($row)) {
            throw new \Exception("Модуль '{$module_id}' не установлен");
        }

        return $row;
    }


    /**
     * Возвращает путь к директории миграций модуля.
     *
     * @param string $module_id Идентификатор модуля
     * @return string
     * @throws \Exception Директория модуля не найдена
     */
    private function getMigrationsDir(string $module_id): string {
        $location = $this->getModuleLocation($module_id);
        if ( ! $location) {
            throw new \Exception("Не найдена директория модуля '{$module_id}'");
        }

        return $location . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'migrations';
    }


    /**
     * Находит файлы миграций модуля и сортирует их по дате и времени из имени файла.
     *
     * Имя файла должно иметь формат YYYY-MM-DD_HHMMSS_<имя>.php.
     *
     * @param string $module_id Идентификатор модуля
     * @return array Список миграций, ключ — идентификатор миграции (имя файла без .php)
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
        $rows = $this->db->fetchAll("
            SELECT migration
            FROM core_module_migrations
            WHERE module_id = ?
            ORDER BY id
        ", $module_id);

        return array_values(array_map(static function (array $row): string {
            return $row['migration'];
        }, $rows));
    }


    /**
     * Возвращает идентификатор текущего пользователя для записи в историю миграций.
     *
     * @return int|null
     */
    private function getLastUser(): ?int {
        if ( ! Registry::isRegistered('auth')) {
            return null;
        }

        $auth = Registry::get('auth');
        if ( ! empty($auth->ID) && (int)$auth->ID > 0) {
            return (int)$auth->ID;
        }

        return null;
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
     * @param string $module_id Идентификатор модуля
     * @param string $migration_id Идентификатор миграции
     * @param string $direction Направление: up или down
     * @param array $file Описание файла миграции
     * @return void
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
     */
    public function getStatus(string $module_id = ''): array {
        if ($module_id !== '') {
            return [$this->getModuleStatus($module_id)];
        }

        $modules = $this->db->fetchAll("SELECT module_id FROM core_modules ORDER BY module_id");
        $result  = [];
        foreach ($modules as $module) {
            $status = $this->getModuleStatus($module['module_id']);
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
     */
    private function getModuleStatus(string $module_id): array {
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

        $log      = [];
        $lastuser = $this->getLastUser();

        foreach ($pending as $id) {
            $this->executeMigration($module_id, $id, 'up', $migrations[$id]);

            $this->db->insert(self::TABLE, [
                'module_id' => $module_id,
                'version'   => $module_row['version'],
                'migration' => $id,
                'lastuser'  => $lastuser,
            ]);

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

        $where = $this->db->quoteInto('module_id = ?', $module_id)
            . ' AND ' . $this->db->quoteInto('migration = ?', $migration);
        $this->db->delete(self::TABLE, $where);

        return ["Откатена миграция {$module_id}: {$migration}"];
    }
}
