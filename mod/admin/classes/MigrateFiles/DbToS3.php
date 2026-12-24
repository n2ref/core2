<?php
namespace Core2\Mod\Admin\MigrateFiles;

require_once __DIR__ . '/../MigrateFiles.php';

use Core2\ClientS3;


/**
 * Перенос файлов из таблиц *_files в S3
 */
class DbToS3 extends \Core2\Mod\Admin\MigrateFiles {

    /**
     * Примерное время загрузки одного файла в S3 (сек)
     */
    private const S3_UPLOAD_SECONDS_PER_FILE = 0.1;


    /**
     * Подсчёт файлов и вывод примерного времени переноса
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

            $count = $this->countTableFiles($table['name'], $table['has_content'], $table['has_thumb']);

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
        $estimate   = $this->formatDuration($totalFiles * self::S3_UPLOAD_SECONDS_PER_FILE);

        $summary = "\n"
            . "Таблиц: " . count($tables) . "\n"
            . "Строк с файлами: {$totalRows}\n"
            . "Файлов к выгрузке: {$totalFiles} (content: {$totalContent}, thumb: {$totalThumb})\n"
            . "Примерное время выгрузки: ~{$estimate} "
            . "(из расчёта " . self::S3_UPLOAD_SECONDS_PER_FILE . " сек/файл)";

        if ( ! $this->config->s3) {
            $summary .= "\nВНИМАНИЕ: секция s3 в конфиге не найдена.";
        }

        return $summary . "\n\n"
            . "Для запуска выгрузки выполните:\n"
            . "php cli.php --module admin --action migrateFilesDbToS3 --param migrate\n"
            . "php cli.php --module admin --action migrateFilesDbToS3 --param migrate_force";
    }


    /**
     * Перенос файлов в S3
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

        $client->ensureBucket($bucket);

        $totalFiles        = 0;
        $this->fileNumber  = 0;

        foreach ($tables as $table) {
            $totalFiles += $this->migrateTableToS3($client, $bucket, $table, $is_force);
        }

        return "Файлов перенесено (content + thumb): {$totalFiles}";
    }


    /**
     * Подсчёт количества файлов в таблице
     *
     * @param string $table
     * @param bool   $hasContent
     * @param bool   $hasThumb
     * @return array
     */
    private function countTableFiles(string $table, bool $hasContent, bool $hasThumb): array {

        $quotedTable = $this->db->quoteIdentifier($table);
        $contentCol  = $this->db->quoteIdentifier('content');
        $thumbCol    = $this->db->quoteIdentifier('thumb');

        $conditions   = [];
        $contentExpr  = '0';
        $thumbExpr    = '0';

        if ($hasContent) {
            $conditions[] = "({$contentCol} IS NOT NULL AND {$contentCol} <> '')";
            $contentExpr  = "SUM(CASE WHEN {$contentCol} IS NOT NULL AND {$contentCol} <> '' THEN 1 ELSE 0 END)";
        }

        if ($hasThumb) {
            $conditions[] = "({$thumbCol} IS NOT NULL AND {$thumbCol} <> '')";
            $thumbExpr    = "SUM(CASE WHEN {$thumbCol} IS NOT NULL AND {$thumbCol} <> '' THEN 1 ELSE 0 END)";
        }

        $where = implode(' OR ', $conditions);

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
     * Перенос файлов одной таблицы в S3
     * @param ClientS3 $client
     * @param string   $bucket
     * @param array    $tableInfo
     * @param bool     $is_force
     * @return int
     * @throws \Zend_Db_Adapter_Exception
     * @throws \Exception
     */
    private function migrateTableToS3(ClientS3 $client, string $bucket, array $tableInfo, bool $is_force = false): int {

        $table       = $tableInfo['name'];
        $hasContent  = $tableInfo['has_content'];
        $hasThumb    = $tableInfo['has_thumb'];
        $hasStorage  = $tableInfo['has_storage'];
        $hasType     = $tableInfo['has_type'] ?? false;

        $quotedTable = $this->db->quoteIdentifier($table);
        $idCol       = $this->db->quoteIdentifier('id');
        $refidCol    = $this->db->quoteIdentifier('refid');
        $filenameCol = $this->db->quoteIdentifier('filename');
        $hashCol     = $this->db->quoteIdentifier('hash');
        $contentCol  = $this->db->quoteIdentifier('content');
        $thumbCol    = $this->db->quoteIdentifier('thumb');
        $storageCol  = $this->db->quoteIdentifier('storage');
        $typeCol     = $this->db->quoteIdentifier('type');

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

        $conditions = [];
        if ($hasContent) {
            $conditions[] = "OCTET_LENGTH({$contentCol}) > 0";
        }
        if ($hasThumb) {
            $conditions[] = "OCTET_LENGTH({$thumbCol}) > 0";
        }

        $where   = implode(' OR ', $conditions);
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

            if ($content === '' && $thumb === '') {
                continue;
            }

            $storageData    = $this->parseStorage($storage);
            $baseKey        = $storageData['key'] ?? null;
            $keyTimestamp   = null;

            if ( ! $baseKey) {
                $hashForKey = $hash;

                if ($hashForKey === '') {
                    $hashForKey = md5($content !== '' ? $content : $thumb);
                }

                $keyTimestamp = $this->getRelatedTimestamp($table, $row['refid']);
                $baseKey      = $client->buildFileKey(
                    $this->getRelatedTableName($table),
                    $row['refid'],
                    $hashForKey,
                    $filename,
                    $type,
                    $keyTimestamp
                );
            }

            if ($content !== '') {
                $key    = $baseKey;
                $marker = null;

                if ($hasStorage) {
                    $marker = "S3|{$bucket}|{$key}";

                    if (strlen($marker) > 255) {
                        $error_message = "Слишком длинное значение storage для {$table} / {$filename}: {$marker}";

                        if ($is_force) {
                            echo "{$error_message}\n";
                            continue;
                        }

                        throw new \Exception($error_message);
                    }
                }

                try {
                    $this->putObjectWithVerify($client, $bucket, $key, $content);
                } catch (\Exception $e) {
                    $error_message = "Ошибка выгрузки {$table} / {$filename} / content (s3://{$bucket}/{$key}): " . $e->getMessage();

                    if ($is_force) {
                        echo "{$error_message}\n";
                        continue;
                    }

                    throw new \Exception($error_message, 0, $e);
                }

                $update = ['content' => null];

                if ($marker !== null) {
                    $update['storage'] = $marker;
                }

                try {
                    $this->db->update(
                        $table,
                        $update,
                        $this->db->quoteInto("{$idCol} = ?", $row['id'])
                    );
                } catch (\Zend_Db_Adapter_Exception $e) {
                    $error_message = "Ошибка обновления {$table} / {$filename} / content: " . $e->getMessage();

                    if ($is_force) {
                        echo "{$error_message}\n";
                        continue;
                    }

                    throw $e;
                }

                $this->fileNumber++;
                echo "{$this->fileNumber}\t{$table}\t{$filename}\tcontent\ts3://{$bucket}/{$key}\n";
                $counter++;
            }

            if ($thumb !== '') {
                $key = $client->buildThumbKey($baseKey);

                try {
                    $this->putObjectWithVerify($client, $bucket, $key, $thumb);
                } catch (\Exception $e) {
                    $error_message = "Ошибка выгрузки {$table} / {$filename} / thumb (s3://{$bucket}/{$key}): " . $e->getMessage();

                    if ($is_force) {
                        echo "{$error_message}\n";
                        continue;
                    }

                    throw new \Exception($error_message, 0, $e);
                }

                $update = ['thumb' => null];

                // Если hash пустой, а content уже не будет (тамбнейл-онли),
                // сохраняем hash от тамбнейла, чтобы File мог найти ключ в S3
                if ($content === '' && $hash === '') {
                    $update['hash'] = md5($thumb);
                }

                // Тамбнейл-онли без даты в связанной таблице: сохраняем ключ в storage,
                // иначе File не сможет восстановить дату в пути ключа
                if ($content === '' && $hasStorage && ! $storageData && $keyTimestamp === null) {
                    $marker = "S3|{$bucket}|{$baseKey}";

                    if (strlen($marker) <= 255) {
                        $update['storage'] = $marker;
                    }
                }

                try {
                    $this->db->update(
                        $table,
                        $update,
                        $this->db->quoteInto("{$idCol} = ?", $row['id'])
                    );
                } catch (\Zend_Db_Adapter_Exception $e) {
                    $error_message = "Ошибка обновления {$table} / {$filename} / thumb: " . $e->getMessage();

                    if ($is_force) {
                        echo "{$error_message}\n";
                        continue;
                    }

                    throw $e;
                }

                $this->fileNumber++;
                echo "{$this->fileNumber}\t{$table}\t{$filename}\tthumb\ts3://{$bucket}/{$key}\n";
                $counter++;
            }
        }

        return $counter;
    }


    /**
     * Загрузка объекта в S3 с проверкой размера
     *
     * @param ClientS3 $client
     * @param string   $bucket
     * @param string   $key
     * @param string   $body
     * @return void
     * @throws \Exception
     */
    private function putObjectWithVerify(ClientS3 $client, string $bucket, string $key, string $body): void {

        $size = strlen($body);

        if ($size === 0) {
            throw new \Exception("Пустое содержимое файла");
        }

        $info = $client->getFileInfo($key, $bucket);

        if ($info) {
            $s3Size = (int)($info['size'] ?? 0);

            if ($s3Size === $size) {
                // Файл уже есть в S3 и совпадает по размеру — считаем его переданным
                return;
            }

            throw new \Exception(
                "Файл s3://{$bucket}/{$key} уже существует в S3 с другим размером " .
                "({$s3Size} байт, ожидается {$size} байт)"
            );
        }

        $client->writeFile($key, $body, null, $bucket);

        $info         = $client->getFileInfo($key, $bucket);
        $uploadedSize = (int)($info['size'] ?? 0);

        if ($uploadedSize !== $size) {
            throw new \Exception(
                "Размер в S3 ({$uploadedSize}) не совпадает с размером файла ({$size})"
            );
        }
    }
}
