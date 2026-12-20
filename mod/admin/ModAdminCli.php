<?php

require_once __DIR__ . '/../../inc/classes/Common.php';
require_once __DIR__ . '/../../inc/classes/SessionStore.php';
require_once __DIR__ . '/classes/MigrateFiles/DbToS3.php';
require_once __DIR__ . '/classes/MigrateFiles/S3ToDb.php';
require_once __DIR__ . '/classes/modules/ModuleMigrations.php';


/**
 *
 */
class ModAdminCli extends Common {

    /**
     * Сброс накопленных в memcached данных о сессиях пользователей в core_session.
     *
     * @return string
     */
    public function syncSessions() {

        $count = (new \Core2\SessionStore())->flush();

        return "Session sync: {$count}";
    }


    /**
     * Перенос файлов из таблиц *_files в S3.
     * Без параметра показывает список таблиц, количество файлов и примерное время.
     * Для запуска выгрузки нужно передать параметр: --param migrate
     * @param string $migrate_level (migrate, migrate_force)
     * @return string
     * @no_cron
     */
    public function migrateFilesDbToS3(string $migrate_level = ''): string {

        try {
            $migrate = new \Core2\Mod\Admin\MigrateFiles\DbToS3();

            switch ($migrate_level) {
                case 'migrate':       return $migrate->migrateFiles(); break;
                case 'migrate_force': return $migrate->migrateFiles(true); break;
                default:              return $migrate->countFiles(); break;
            }

        } catch (\Throwable $e) {
            echo "ERROR: " . $e->getMessage() . "\n";

            return '';
        }
    }


    /**
     * Перенос файлов из S3 в таблицы *_files.
     * Без параметра показывает список таблиц, количество файлов и примерное время.
     * Для запуска переноса нужно передать параметр: --param migrate
     * @param string $migrate_level (migrate, migrate_force)
     * @return string
     * @no_cron
     */
    public function migrateFilesS3ToDb(string $migrate_level = ''): string {

        try {
            $migrate = new \Core2\Mod\Admin\MigrateFiles\S3ToDb();

            switch ($migrate_level) {
                case 'migrate':       return $migrate->migrateFiles(); break;
                case 'migrate_force': return $migrate->migrateFiles(true); break;
                default:              return $migrate->countFiles(); break;
            }


        } catch (\Throwable $e) {
            echo "ERROR: " . $e->getMessage() . "\n";

            return '';
        }
    }


    /**
     * Список миграций модулей и их статус.
     * Для одного модуля: --param <module_id>
     * @param string $module_id
     * @return string
     * @no_cron
     * @throws \Monolog\Handler\MissingExtensionException
     */
    public function moduleMigrations(string $module_id = ''): string {

        try {
            $statuses = (new \Core2\ModuleMigrations())->getStatus($module_id);
            if (empty($statuses)) {
                return 'Миграции не найдены.';
            }

            $lines = [];
            foreach ($statuses as $status) {
                $lines[] = "Модуль {$status['module_id']} v{$status['version']}";
                foreach ($status['items'] as $item) {
                    $mark = $item['applied'] ? '[x]' : '[ ]';
                    $lines[] = "  {$mark} {$item['id']}";
                }
            }

            return implode(PHP_EOL, $lines);

        } catch (\Throwable $e) {
            $this->log->error('Ошибка получения статуса миграций модулей', $e);

            return 'ERROR: ' . $e->getMessage();
        }
    }


    /**
     * Применить неприменённые миграции модуля.
     * Параметры: <module_id> [<migration>]
     * @param string $module_id
     * @param string $migration
     * @return string
     * @no_cron
     * @throws Exception
     */
    public function moduleMigrate(string $module_id = '', string $migration = ''): string {

        if ($module_id === '') {
            return 'ERROR: не указан module_id';
        }

        try {
            $log = (new \Core2\ModuleMigrations())->apply($module_id, $migration);

            return implode(PHP_EOL, $log);

        } catch (\Throwable $e) {
            $this->log->critical("Ошибка применения миграций модуля '{$module_id}'", $e);

            return 'ERROR: ' . $e->getMessage();
        }
    }


    /**
     * Откатить последнюю применённую миграцию модуля.
     * Параметры: <module_id> [<migration>]
     * @param string $module_id
     * @param string $migration
     * @return string
     * @no_cron
     * @throws Exception
     */
    public function moduleRollback(string $module_id = '', string $migration = ''): string {

        if ($module_id === '') {
            return 'ERROR: не указан module_id';
        }

        try {
            $log = (new \Core2\ModuleMigrations())->rollback($module_id, $migration);

            return implode(PHP_EOL, $log);

        } catch (\Throwable $e) {
            $this->log->critical("Ошибка отката миграций модуля '{$module_id}'", $e);

            return 'ERROR: ' . $e->getMessage();
        }
    }
}
