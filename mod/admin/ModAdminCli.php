<?php

require_once __DIR__ . '/../../inc/classes/Common.php';
require_once __DIR__ . '/../../inc/classes/SessionStore.php';
require_once __DIR__ . '/classes/MigrateFiles/DbToS3.php';
require_once __DIR__ . '/classes/MigrateFiles/S3ToDb.php';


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
     *
     * Без параметра показывает список таблиц, количество файлов и примерное время.
     * Для запуска выгрузки нужно передать параметр: --param 1
     *
     * @param mixed $upload
     * @return string
     * @no_cron
     */
    public function migrateFilesDbToS3(string|bool $upload = false): string {

        $upload = (bool)$upload;

        try {
            $migrate = new \Core2\Mod\Admin\MigrateFiles\DbToS3();

            return $upload
                ? $migrate->migrateFiles()
                : $migrate->countFiles();

        } catch (\Throwable $e) {
            echo "ERROR: " . $e->getMessage() . "\n";

            return '';
        }
    }


    /**
     * Перенос файлов из S3 в таблицы *_files.
     *
     * Без параметра показывает список таблиц, количество файлов и примерное время.
     * Для запуска переноса нужно передать параметр: --param 1
     *
     * @param string|bool $download
     * @return string
     * @no_cron
     */
    public function migrateFilesS3ToDb(string|bool $download = false): string {

        $download = (bool)$download;

        try {
            $migrate = new \Core2\Mod\Admin\MigrateFiles\S3ToDb();

            return $download
                ? $migrate->migrateFiles()
                : $migrate->countFiles();

        } catch (\Throwable $e) {
            echo "ERROR: " . $e->getMessage() . "\n";

            return '';
        }
    }
}
