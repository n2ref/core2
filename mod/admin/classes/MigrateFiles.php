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
     * Активная схема БД
     */
    protected ?string $schema = null;

    /**
     * Кэш колонок таблиц
     * @var array<string, array<int, string>>
     */
    private array $tableColumnsCache = [];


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

        $schema = $this->getSchema();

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

            $columns = $this->getTableColumns($name);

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
     * Активная схема БД
     *
     * @return string
     * @throws \Exception
     */
    protected function getSchema(): string {

        if ($this->schema !== null) {
            return $this->schema;
        }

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

        $this->schema = (string)$schema;

        return $this->schema;
    }


    /**
     * Колонки таблицы (в нижнем регистре)
     *
     * @param string $table
     * @return array<int, string>
     * @throws \Exception
     */
    protected function getTableColumns(string $table): array {

        $cacheKey = strtolower($table);

        if ( ! isset($this->tableColumnsCache[$cacheKey])) {
            $columns = $this->db->fetchCol(
                "SELECT column_name AS column_name
                   FROM information_schema.columns
                  WHERE table_schema = ?
                    AND table_name = ?",
                [$this->getSchema(), $table]
            );

            $this->tableColumnsCache[$cacheKey] = array_map('strtolower', $columns ?: []);
        }

        return $this->tableColumnsCache[$cacheKey];
    }


    /**
     * Имя связанной таблицы для таблицы *_files
     *
     * @param string $filesTable
     * @return string
     */
    protected function getRelatedTableName(string $filesTable): string {

        return str_ends_with($filesTable, '_files')
            ? substr($filesTable, 0, -strlen('_files'))
            : $filesTable;
    }


    /**
     * Timestamp даты создания объекта связанной таблицы по refid
     *
     * @param string $filesTable
     * @param mixed  $refid
     * @return int|null
     * @throws \Exception
     */
    protected function getRelatedTimestamp(string $filesTable, $refid): ?int {

        if ($refid === null || $refid === '') {
            return null;
        }

        $relatedTable = $this->getRelatedTableName($filesTable);
        $columns      = $this->getTableColumns($relatedTable);
        $dateColumns  = array_values(array_intersect(['date_created', 'date_add'], $columns));

        if (empty($dateColumns)) {
            return null;
        }

        $quotedTable = $this->db->quoteIdentifier($relatedTable);
        $quotedId    = $this->db->quoteIdentifier('id');
        $select      = [];

        foreach ($dateColumns as $dateColumn) {
            $select[] = $this->db->quoteIdentifier($dateColumn);
        }

        $row = $this->db->fetchRow(
            "SELECT " . implode(', ', $select) . "
               FROM {$quotedTable}
              WHERE {$quotedId} = ?
              LIMIT 1",
            $refid
        );

        if ( ! $row) {
            return null;
        }

        $value = null;

        foreach ($dateColumns as $dateColumn) {
            if ( ! empty($row[$dateColumn])) {
                $value = $row[$dateColumn];
                break;
            }
        }

        if ( ! $value) {
            return null;
        }

        $timestamp = strtotime((string)$value);

        return $timestamp !== false ? $timestamp : null;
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
            'key'    => $this->normalizeStorageKey($key),
        ];
    }


    /**
     * Приведение старого ключа storage, указывающего на thumb,
     * к ключу content:
     * - <key>_thumb -> <key>
     * - <key>_thumb.<ext> -> <key>.<ext>
     *
     * @param string $key
     * @return string
     */
    protected function normalizeStorageKey(string $key): string {

        if (str_ends_with($key, self::S3_THUMB_SUFFIX)) {
            return substr($key, 0, -strlen(self::S3_THUMB_SUFFIX));
        }

        $ext = pathinfo($key, PATHINFO_EXTENSION);

        if ($ext !== '') {
            $suffix = self::S3_THUMB_SUFFIX . '.' . $ext;

            if (str_ends_with($key, $suffix)) {
                return substr($key, 0, -strlen($suffix)) . '.' . $ext;
            }
        }

        return $key;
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
