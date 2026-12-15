<?php

namespace Core2\Mod\Admin;

require_once __DIR__ . '/../../../inc/classes/Common.php';
require_once __DIR__ . '/../../../inc/classes/ClientS3.php';

use Core2\ClientS3;


/**
 * Базовый класс переноса файлов между таблицами *_files и S3
 */
abstract class MigrateFiles extends \Common {

    /**
     * Суффикс ключа тамбнейла в S3 (совпадает с File::S3_THUMB_SUFFIX)
     */
    protected const S3_THUMB_SUFFIX = '_thumb';

    /**
     * Пауза между обработкой файлов при миграции (микросекунды)
     */
    protected const FILE_DELAY_MICROSECONDS = 100_000;

    /**
     * Порядковый номер переносимого файла
     */
    protected int $fileNumber = 0;


    /**
     * Подсчёт файлов и вывод примерного времени переноса
     *
     * @return string
     */
    abstract public function countFiles(): string;


    /**
     * Перенос файлов
     * @param bool $is_force
     * @return string
     */
    abstract public function migrateFiles(bool $is_force = false): string;


    /**
     * Поиск подходящих таблиц *_files в активной базе данных
     *
     * @return array
     * @throws \Exception
     */
    protected function getFilesTables(): array {

        $adapter = '';

        if ($this->config->database && ! empty($this->config->database->adapter)) {
            $adapter = (string)$this->config->database->adapter;
        }

        if (stripos($adapter, 'Pgsql') !== false) {
            $schema = $this->db->fetchOne("SELECT current_schema()");
        } else {
            $schema = $this->db->fetchOne("SELECT DATABASE()");
        }

        if ( ! $schema) {
            throw new \Exception("Не удалось определить активную базу данных");
        }

        $tableNames = $this->db->fetchCol(
            "SELECT table_name
               FROM information_schema.tables
              WHERE table_schema = ?
                AND table_type = 'BASE TABLE'
                AND table_name LIKE ?
              ORDER BY table_name",
            [$schema, '%\\_files']
        );

        $result = [];

        foreach ($tableNames ?: [] as $name) {

            $columns = $this->db->fetchCol(
                "SELECT column_name AS column_name
                   FROM information_schema.columns
                  WHERE table_schema = ?
                    AND table_name = ?",
                [$schema, $name]
            );
            $columns = array_map('strtolower', $columns ?: []);

            $hasContent = in_array('content', $columns, true);
            $hasThumb   = in_array('thumb', $columns, true);
            $hasStorage = in_array('storage', $columns, true);
            $hasBase    = ! array_diff(['id', 'refid', 'filename', 'hash'], $columns);

            if ( ! $hasBase || ( ! $hasContent && ! $hasThumb)) {
                continue;
            }

            // Без storage нельзя сохранить ссылку на content в S3
            if ($hasContent && ! $hasStorage) {
                continue;
            }

            $result[] = [
                'name'        => $name,
                'has_content' => $hasContent,
                'has_thumb'   => $hasThumb,
                'has_storage' => $hasStorage,
                'has_type'    => in_array('type', $columns, true),
            ];
        }

        return $result;
    }


    /**
     * Значение blob-поля в виде строки
     * (PDO_Pgsql может возвращать bytea как поток)
     *
     * @param mixed $value
     * @return string
     */
    protected function readBlobValue($value): string {

        if (is_resource($value)) {
            $data = stream_get_contents($value);

            return $data === false ? '' : $data;
        }

        return (string)$value;
    }


    /**
     * Разбор storage на бакет и ключ объекта в S3
     *
     * @param string $storage
     * @return array{bucket: string, key: string}|null
     */
    protected function parseStorage(string $storage): ?array {

        $s = explode('|', $storage);

        if ($s[0] !== 'S3' || empty($s[1]) || empty($s[2])) {
            return null;
        }

        $key = $s[2];

        if (isset($s[3], $s[4])) {
            $key .= "|{$s[3]}|{$s[4]}";
        }

        return [
            'bucket' => $s[1],
            'key'    => $key,
        ];
    }


    /**
     * @param mixed $s3
     * @return ClientS3
     * @throws \Exception
     */
    protected function createClientS3($s3): ClientS3 {

        return new ClientS3($s3);
    }


    /**
     * @param float $seconds
     * @return string
     */
    protected function formatDuration(float $seconds): string {

        $seconds = max(0, (int)round($seconds));

        if ($seconds < 60) {
            return "{$seconds} сек";
        }

        $minutes = intdiv($seconds, 60);
        $rest    = $seconds % 60;

        if ($minutes < 60) {
            return "{$minutes} мин {$rest} сек";
        }

        $hours   = intdiv($minutes, 60);
        $minutes = $minutes % 60;

        return "{$hours} ч {$minutes} мин";
    }
}
