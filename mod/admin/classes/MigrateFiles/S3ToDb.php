<?php

namespace Core2\Mod\Admin\MigrateFiles;

require_once __DIR__ . '/../MigrateFiles.php';

use Core2\ClientS3;


/**
 * Перенос файлов из S3 обратно в таблицы *_files
 */
class S3ToDb extends \Core2\Mod\Admin\MigrateFiles {

    /**
     * Примерное время скачивания одного файла из S3 (сек)
     */
    private const S3_DOWNLOAD_SECONDS_PER_FILE = 0.1;

    /**
     * Количество файлов, которых нет в S3
     */
    private int $missingCount = 0;


    /**
     * Подсчёт файлов в S3 и вывод примерного времени переноса
     *
     * @return string
     * @throws \Exception
     */
    public function countFiles(): string {

        $tables = $this->getFilesTables();

        if (empty($tables)) {
            return "Подходящие таблицы *_files не найдены.";
        }

        $totalContent = 0;
        $totalThumb   = 0;
        $totalRows    = 0;

        echo "Подсчёт файлов по таблицам (может занять время):\n";

        foreach ($tables as $table) {
            echo "{$table['name']}: ";

            $count = $this->countTableFilesToDb($table);

            $totalContent += $count['content'];
            $totalThumb   += $count['thumb'];
            $totalRows    += $count['rows'];

            echo sprintf(
                "content=%d, thumb=%d\n",
                $count['content'],
                $count['thumb']
            );

            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        }

        $totalFiles = $totalContent + $totalThumb;
        $estimate   = $this->formatDuration($totalFiles * self::S3_DOWNLOAD_SECONDS_PER_FILE);

        $summary = "\n"
            . "Таблиц: " . count($tables) . "\n"
            . "Строк с файлами: {$totalRows}\n"
            . "Файлов к переносу: {$totalFiles} (content: {$totalContent}, thumb: {$totalThumb})\n"
            . "Примерное время переноса: ~{$estimate} "
            . "(из расчёта " . self::S3_DOWNLOAD_SECONDS_PER_FILE . " сек/файл)";

        if ( ! $this->config->s3) {
            $summary .= "\nВНИМАНИЕ: секция s3 в конфиге не найдена.";
        }

        return $summary . "\n\n"
            . "Для запуска переноса выполните:\n"
            . "php cli.php --module admin --action migrateFilesS3ToDb --param migrate\n"
            . "php cli.php --module admin --action migrateFilesS3ToDb --param migrate_force";
    }


    /**
     * Перенос файлов из S3 в БД
     * @param bool $is_force
     * @return string
     * @throws \Exception
     */
    public function migrateFiles(bool $is_force = false): string {

        if ( ! $this->config->s3) {
            throw new \Exception("S3 settings not found");
        }

        $tables = $this->getFilesTables();

        if (empty($tables)) {
            return "Подходящие таблицы *_files не найдены.";
        }

        $client = $this->createClientS3($this->config->s3);
        $bucket = $client->getBucket();

        $this->missingCount = 0;
        $totalFiles         = 0;
        $this->fileNumber   = 0;

        foreach ($tables as $table) {
            $totalFiles += $this->migrateTableToDb($client, $bucket, $table, $is_force);
        }

        if ($this->missingCount > 0) {
            echo "\nНе удалось перенести файлов (нет в S3): {$this->missingCount}\n";
        }

        return "Файлов перенесено (content + thumb): {$totalFiles}";
    }


    /**
     * Подсчёт файлов в S3 для таблицы
     *
     * @param array $tableInfo
     * @return array
     */
    private function countTableFilesToDb(array $tableInfo): array {

        $table      = $tableInfo['name'];
        $hasContent = $tableInfo['has_content'];
        $hasThumb   = $tableInfo['has_thumb'];
        $hasStorage = $tableInfo['has_storage'];
        $hasType    = $tableInfo['has_type'] ?? false;

        $quotedTable = $this->db->quoteIdentifier($table);
        $contentCol  = $this->db->quoteIdentifier('content');
        $thumbCol    = $this->db->quoteIdentifier('thumb');
        $storageCol  = $this->db->quoteIdentifier('storage');
        $hashCol     = $this->db->quoteIdentifier('hash');
        $typeCol     = $this->db->quoteIdentifier('type');

        [$contentCond, $thumbCond] = $this->getMigrationConditions(
            $hasContent, $hasThumb, $hasStorage, $hasType,
            $contentCol, $thumbCol, $storageCol, $hashCol, $typeCol
        );

        $conditions = array_filter([$contentCond, $thumbCond]);

        if (empty($conditions)) {
            return ['rows' => 0, 'content' => 0, 'thumb' => 0];
        }

        $where       = implode(' OR ', $conditions);
        $contentExpr = $contentCond ? "SUM(CASE WHEN {$contentCond} THEN 1 ELSE 0 END)" : '0';
        $thumbExpr   = $thumbCond ? "SUM(CASE WHEN {$thumbCond} THEN 1 ELSE 0 END)" : '0';

        $row = $this->db->fetchRow(
            "SELECT COUNT(*) AS rows_count,
                    {$contentExpr} AS content_count,
                    {$thumbExpr} AS thumb_count
               FROM {$quotedTable}
              WHERE {$where}"
        );

        return [
            'rows'    => (int)($row['rows_count'] ?? 0),
            'content' => (int)($row['content_count'] ?? 0),
            'thumb'   => (int)($row['thumb_count'] ?? 0),
        ];
    }


    /**
     * Перенос файлов одной таблицы из S3 в БД
     * @param ClientS3 $client
     * @param string   $bucket
     * @param array    $tableInfo
     * @param bool     $is_force
     * @return int
     * @throws \Zend_Db_Adapter_Exception
     * @throws \Exception
     */
    private function migrateTableToDb(ClientS3 $client, string $bucket, array $tableInfo, bool $is_force = false): int {

        $table      = $tableInfo['name'];
        $hasContent = $tableInfo['has_content'];
        $hasThumb   = $tableInfo['has_thumb'];
        $hasStorage = $tableInfo['has_storage'];
        $hasType    = $tableInfo['has_type'] ?? false;

        $quotedTable = $this->db->quoteIdentifier($table);
        $idCol       = $this->db->quoteIdentifier('id');
        $refidCol    = $this->db->quoteIdentifier('refid');
        $filenameCol = $this->db->quoteIdentifier('filename');
        $hashCol     = $this->db->quoteIdentifier('hash');
        $contentCol  = $this->db->quoteIdentifier('content');
        $thumbCol    = $this->db->quoteIdentifier('thumb');
        $storageCol  = $this->db->quoteIdentifier('storage');
        $typeCol     = $this->db->quoteIdentifier('type');

        [$contentCond, $thumbCond] = $this->getMigrationConditions(
            $hasContent, $hasThumb, $hasStorage, $hasType,
            $contentCol, $thumbCol, $storageCol, $hashCol, $typeCol
        );

        $conditions = array_filter([$contentCond, $thumbCond]);

        if (empty($conditions)) {
            return 0;
        }

        $where = implode(' OR ', $conditions);

        $select = "{$idCol}, {$refidCol}, {$filenameCol}, {$hashCol}";

        if ($hasStorage) {
            $select .= ", {$storageCol}";
        }
        if ($hasContent) {
            $select .= ", {$contentCol}";
        }
        if ($hasThumb) {
            $select .= ", {$thumbCol}";
        }
        if ($hasType) {
            $select .= ", {$typeCol}";
        }

        $lastId  = 0;
        $counter = 0;

        while (true) {
            if ($lastId > 0) {
                usleep(self::FILE_DELAY_MICROSECONDS);
            }

            $row = $this->db->fetchRow(
                "SELECT {$select}
                   FROM {$quotedTable}
                  WHERE {$idCol} > ?
                    AND ({$where})
                  ORDER BY {$idCol} ASC
                  LIMIT 1",
                $lastId
            );

            if ( ! $row) {
                break;
            }

            $lastId = (int)$row['id'];

            $content  = $hasContent ? $this->readBlobValue($row['content'] ?? null) : '';
            $thumb    = $hasThumb ? $this->readBlobValue($row['thumb'] ?? null) : '';
            $storage  = $hasStorage ? (string)($row['storage'] ?? '') : '';
            $hash     = trim((string)($row['hash'] ?? ''));
            $type     = $hasType ? (string)($row['type'] ?? '') : '';
            $filename = str_replace(["\r", "\n", "\t"], ' ', (string)($row['filename'] ?? ''));

            $storageData   = $this->parseStorage($storage);
            $update        = [];
            $echo          = [];
            $deleteObjects = [];

            if ($hasContent && $storageData) {
                $s3Bucket = $storageData['bucket'];
                $s3Key    = $storageData['key'];

                if ($content === '') {
                    $contentBody = null;

                    try {
                        $contentBody = $this->getObjectBody($client, $s3Bucket, $s3Key);

                    } catch (\Exception $e) {
                        $error_message = "Ошибка переноса {$table} / {$filename} / content (s3://{$s3Bucket}/{$s3Key}): " . $e->getMessage();

                        if ($is_force) {
                            echo "{$error_message}\n";
                            continue;
                        }

                        throw new \Exception($error_message, 0, $e);
                    }

                    if ($contentBody === null) {
                        $missingFile = "{$table}\t{$filename}\tcontent\ts3://{$s3Bucket}/{$s3Key}";
                        echo "{$missingFile}\tERROR: файл не найден в S3\n";

                        $this->missingCount++;

                    } else {
                        $update['content'] = $contentBody;
                        $echo[] = "{$table}\t{$filename}\tcontent\ts3://{$s3Bucket}/{$s3Key}";
                        $deleteObjects[] = ['bucket' => $s3Bucket, 'key' => $s3Key];
                        $update['storage'] = null;
                    }

                } else {
                    // content уже в БД: если файл есть и в S3, он не перезаписывается,
                    // а при расхождении размеров выводится ошибка
                    try {
                        $this->verifyContentMatchesS3($client, $s3Bucket, $s3Key, $content);

                    } catch (\Exception $e) {
                        $error_message = "Ошибка переноса {$table} / {$filename} / content (s3://{$s3Bucket}/{$s3Key}): " . $e->getMessage();

                        if ($is_force) {
                            echo "{$error_message}\n";
                        } else {
                            throw new \Exception($error_message, 0, $e);
                        }
                    }

                    $update['storage'] = null;
                }
            }

            if ($hasThumb && $thumb === '' && ($storageData || $hash !== '')) {
                if ( ! $hasType || strpos($type, 'image/') === 0) {
                    if ($storageData) {
                        $s3Bucket = $storageData['bucket'];
                        $baseKeys = [$storageData['key']];

                    } else {
                        $s3Bucket      = $bucket;
                        $relatedTable  = $this->getRelatedTableName($table);
                        $newBaseKey    = $client->buildFileKey(
                            $relatedTable,
                            $row['refid'],
                            $hash,
                            $filename,
                            $type,
                            $this->getRelatedTimestamp($table, $row['refid'])
                        );

                        // Новый формат ключа, затем старые варианты для совместимости
                        $baseKeys = [
                            $newBaseKey,
                            "{$table}/{$row['refid']}/{$hash}",
                            "{$relatedTable}/{$row['refid']}/{$hash}",
                        ];
                    }

                    $thumbKeys = [];
                    foreach ($baseKeys as $baseKey) {
                        $thumbKeys[] = $client->buildThumbKey($baseKey);
                        $thumbKeys[] = $baseKey . self::S3_THUMB_SUFFIX;
                    }
                    $thumbKeys = array_values(array_unique($thumbKeys));

                    $thumbBody = null;
                    $s3Key     = null;

                    try {
                        foreach ($thumbKeys as $thumbKey) {
                            $body = $this->getObjectBody($client, $s3Bucket, $thumbKey);

                            if ($body !== null) {
                                $thumbBody = $body;
                                $s3Key     = $thumbKey;
                                break;
                            }
                        }

                    } catch (\Exception $e) {
                        $error_message = "Ошибка переноса {$table} / {$filename} / thumb (s3://{$s3Bucket}/" . implode(', ', $thumbKeys) . "): " . $e->getMessage();

                        if ($is_force) {
                            echo "{$error_message}\n";
                        } else {
                            throw new \Exception($error_message, 0, $e);
                        }
                    }

                    if ($thumbBody !== null && $s3Key !== null) {
                        $update['thumb'] = $thumbBody;
                        $echo[] = "{$table}\t{$filename}\tthumb\ts3://{$s3Bucket}/{$s3Key}";
                        $deleteObjects[] = ['bucket' => $s3Bucket, 'key' => $s3Key];
                    }
                }
            }

            if ( ! empty($update)) {
                try {
                    $this->db->update(
                        $table,
                        $update,
                        $this->db->quoteInto("{$idCol} = ?", $row['id'])
                    );
                } catch (\Zend_Db_Adapter_Exception $e) {
                    $error_message = "Ошибка обновления {$table} / {$filename}: " . $e->getMessage();

                    if ($is_force) {
                        echo "{$error_message}\n";
                        continue;
                    }

                    throw $e;
                }

                foreach ($deleteObjects as $object) {
                    try {
                        $client->deleteFile($object['key'], $object['bucket']);

                    } catch (\Exception $e) {
                        $error_message = "Ошибка удаления из S3 s3://{$object['bucket']}/{$object['key']} для {$table} / {$filename}: " . $e->getMessage();

                        if ($is_force) {
                            echo "{$error_message}\n";
                        } else {
                            throw new \Exception($error_message, 0, $e);
                        }
                    }
                }
            }

            foreach ($echo as $line) {
                $this->fileNumber++;
                echo "{$this->fileNumber}\t{$line}\n";
                $counter++;
            }
        }

        return $counter;
    }


    /**
     * Условия выборки файлов, которые нужно перенести из S3 в БД
     *
     * @param bool   $hasContent
     * @param bool   $hasThumb
     * @param bool   $hasStorage
     * @param bool   $hasType
     * @param string $contentCol
     * @param string $thumbCol
     * @param string $storageCol
     * @param string $hashCol
     * @param string $typeCol
     * @return array
     */
    private function getMigrationConditions(
        bool $hasContent,
        bool $hasThumb,
        bool $hasStorage,
        bool $hasType,
        string $contentCol,
        string $thumbCol,
        string $storageCol,
        string $hashCol,
        string $typeCol
    ): array {

        $contentCond = null;

        if ($hasContent && $hasStorage) {
            $contentCond = "({$storageCol} LIKE 'S3|%' AND ({$contentCol} IS NULL OR {$contentCol} = ''))";
        }

        $thumbCond = null;

        if ($hasThumb) {
            $sources = [];

            if ($hasStorage) {
                $sources[] = "{$storageCol} LIKE 'S3|%'";
            }

            $sources[] = "({$hashCol} IS NOT NULL AND {$hashCol} <> '')";

            $thumbCond = "(({$thumbCol} IS NULL OR {$thumbCol} = '') AND (" . implode(' OR ', $sources) . "))";

            if ($hasType) {
                $thumbCond = "({$thumbCond}) AND {$typeCol} LIKE 'image/%'";
            }
        }

        return [$contentCond, $thumbCond];
    }


    /**
     * Скачивание объекта из S3
     *
     * @param ClientS3 $client
     * @param string   $bucket
     * @param string   $key
     * @return string|null
     * @throws \Exception
     */
    private function getObjectBody(ClientS3 $client, string $bucket, string $key): ?string {

        $body = $client->getContent($key, $bucket);

        if ($body === null) {
            return null;
        }

        if ($body === '') {
            throw new \Exception("Объект в S3 пустой");
        }

        return $body;
    }


    /**
     * Проверка, что файл, уже находящийся в БД, совпадает по размеру с объектом в S3
     *
     * @param ClientS3 $client
     * @param string   $bucket
     * @param string   $key
     * @param string   $content - содержимое файла в БД
     * @return void
     * @throws \Exception
     */
    private function verifyContentMatchesS3(ClientS3 $client, string $bucket, string $key, string $content): void {

        $info = $client->getFileInfo($key, $bucket);

        if ( ! $info) {
            // Объекта в S3 нет — файл остаётся только в БД, ссылка снимается
            return;
        }

        $dbSize = strlen($content);
        $s3Size = (int)($info['size'] ?? 0);

        if ($s3Size !== $dbSize) {
            throw new \Exception(
                "Файл уже есть в БД, но размер в S3 другой ({$dbSize} байт в БД, {$s3Size} байт в S3)"
            );
        }
    }
}
