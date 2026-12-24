<?php
namespace Core2;

require_once __DIR__ . '/Common.php';

use Aws\S3\S3Client;
use Aws\S3\Exception\S3Exception;
use Psr\Http\Message\StreamInterface;

/**
 * Клиент S3-хранилища.
 * Параметры подключения берутся из секции [s3] conf.ini:
 * host, bucket, region, access_key, secret_key.
 */
class ClientS3 extends \Common {

    /**
     * @var S3Client
     */
    private S3Client $client;

    /**
     * @var string
     */
    private string $bucket;

    /**
     * @var string
     */
    private string $region;


    /**
     * ClientS3 constructor.
     *
     * @param array<string, mixed>|object|null $config - параметры подключения, по умолчанию из conf.ini
     * @param S3Client|null                    $client - готовый клиент AWS, например для тестов
     * @throws \Exception
     */
    public function __construct(array|object|null $config = null, ?S3Client $client = null) {

        parent::__construct();

        if (is_array($config)) {
            $config = (object)$config;
        }

        $s3 = $config ?: $this->config->get('s3');

        if (empty($s3->bucket) || empty($s3->access_key) || empty($s3->secret_key)) {
            throw new \Exception("S3 settings not found", 404);
        }

        $this->bucket = (string)$s3->bucket;
        $this->region = ! empty($s3->region) ? (string)$s3->region : 'us-west-2';

        $options = [
            'region'      => $this->region,
            'version'     => 'latest',
            'credentials' => [
                'key'    => (string)$s3->access_key,
                'secret' => (string)$s3->secret_key,
            ],
            'retries'     => [
                'mode'         => 'adaptive',
                'max_attempts' => 5,
            ],
        ];

        if ( ! empty($s3->host)) {
            $options['endpoint']                = (string)$s3->host;
            $options['use_path_style_endpoint'] = true;
        }

        $this->client = $client ?: new S3Client($options);
    }


    /**
     * @return S3Client
     */
    public function getClient(): S3Client {

        return $this->client;
    }


    /**
     * @return string
     */
    public function getBucket(): string {

        return $this->bucket;
    }


    /**
     * @return string
     */
    public function getRegion(): string {

        return $this->region;
    }


    /**
     * Формирование ключа нового файла:
     * <таблица>/<год>/<месяц>/<день>/<refid>_<hash>.<расширение>
     *
     * @param string      $table
     * @param int|string  $refid
     * @param string      $hash
     * @param string      $filename
     * @param string|null $mimeType
     * @param int|null    $timestamp
     * @return string
     */
    public function buildFileKey(
        string $table,
        int|string $refid,
        string $hash,
        string $filename,
        ?string $mimeType = null,
        ?int $timestamp = null
    ): string {

        $ext  = $this->extractExtension($filename, $mimeType);
        $date = date('Y/m/d', $timestamp ?? time());

        return "{$table}/{$date}/{$refid}_{$hash}" . ($ext !== '' ? ".{$ext}" : '');
    }


    /**
     * Формирование ключа thumb для ключа файла:
     * <таблица>/<год>/<месяц>/<день>/<refid>_<hash>_thumb.<расширение>
     *
     * @param string $fileKey
     * @return string
     */
    public function buildThumbKey(string $fileKey): string {

        $ext = pathinfo($fileKey, PATHINFO_EXTENSION);

        if ($ext === '') {
            return $fileKey . '_thumb';
        }

        $suffix = '.' . $ext;
        $base   = str_ends_with($fileKey, $suffix)
            ? substr($fileKey, 0, -strlen($suffix))
            : $fileKey;

        return "{$base}_thumb.{$ext}";
    }


    /**
     * Извлечение расширения файла из имени, с fallback по MIME-типу
     *
     * @param string      $filename
     * @param string|null $mimeType
     * @return string
     */
    private function extractExtension(string $filename, ?string $mimeType = null): string {

        $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
        $ext = (string)preg_replace('/[^a-z0-9]+/', '', $ext);

        if ($ext !== '') {
            return $ext;
        }

        $mimeMap = [
            // Изображения
            'image/jpeg'                                                              => 'jpg',
            'image/pjpeg'                                                             => 'jpg',
            'image/png'                                                               => 'png',
            'image/gif'                                                               => 'gif',
            'image/webp'                                                              => 'webp',
            'image/bmp'                                                               => 'bmp',
            'image/svg+xml'                                                           => 'svg',
            'image/tiff'                                                              => 'tiff',
            'image/heic'                                                              => 'heic',
            'image/avif'                                                              => 'avif',
            'image/x-icon'                                                            => 'ico',
            'image/vnd.microsoft.icon'                                                => 'ico',

            // PDF
            'application/pdf'                                                         => 'pdf',

            // Microsoft Office
            'application/msword'                                                      => 'doc',
            'application/vnd.ms-word.document.macroEnabled.12'                        => 'docm',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.template' => 'dotx',
            'application/vnd.ms-word.template.macroEnabled.12'                        => 'dotm',
            'application/vnd.ms-excel'                                                => 'xls',
            'application/vnd.ms-excel.sheet.macroEnabled.12'                          => 'xlsm',
            'application/vnd.ms-excel.template.macroEnabled.12'                       => 'xltm',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'       => 'xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.template'    => 'xltx',
            'application/vnd.ms-powerpoint'                                           => 'ppt',
            'application/vnd.ms-powerpoint.presentation.macroEnabled.12'              => 'pptm',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.openxmlformats-officedocument.presentationml.slideshow'  => 'ppsx',
            'application/vnd.openxmlformats-officedocument.presentationml.template'   => 'potx',
            'application/vnd.ms-outlook'                                              => 'msg',

            // OpenDocument
            'application/vnd.oasis.opendocument.text'                                 => 'odt',
            'application/vnd.oasis.opendocument.text-template'                        => 'ott',
            'application/vnd.oasis.opendocument.spreadsheet'                          => 'ods',
            'application/vnd.oasis.opendocument.spreadsheet-template'                 => 'ots',
            'application/vnd.oasis.opendocument.presentation'                         => 'odp',
            'application/vnd.oasis.opendocument.presentation-template'                => 'otp',
            'application/vnd.oasis.opendocument.graphics'                             => 'odg',
            'application/vnd.oasis.opendocument.formula'                              => 'odf',

            // Текст и разметка
            'text/plain'                                                              => 'txt',
            'text/csv'                                                                => 'csv',
            'application/csv'                                                         => 'csv',
            'text/rtf'                                                                => 'rtf',
            'application/rtf'                                                         => 'rtf',
            'text/html'                                                               => 'html',
            'application/xhtml+xml'                                                   => 'xhtml',
            'text/xml'                                                                => 'xml',
            'application/xml'                                                         => 'xml',
            'application/json'                                                        => 'json',
            'message/rfc822'                                                          => 'eml',

            // Архивы
            'application/zip'                                                         => 'zip',
            'application/x-zip-compressed'                                            => 'zip',
            'application/x-rar-compressed'                                            => 'rar',
            'application/vnd.rar'                                                     => 'rar',
            'application/x-7z-compressed'                                             => '7z',
            'application/gzip'                                                        => 'gz',
            'application/x-tar'                                                       => 'tar',

            // Аудио и видео
            'audio/mpeg'                                                              => 'mp3',
            'audio/mp4'                                                               => 'm4a',
            'audio/ogg'                                                               => 'ogg',
            'audio/wav'                                                               => 'wav',
            'audio/x-wav'                                                             => 'wav',
            'audio/webm'                                                              => 'webm',
            'video/mp4'                                                               => 'mp4',
            'video/webm'                                                              => 'webm',
            'video/ogg'                                                               => 'ogv',
            'video/quicktime'                                                         => 'mov',
            'video/x-msvideo'                                                         => 'avi',
            'video/x-matroska'                                                        => 'mkv',
        ];

        if ( ! $mimeType) {
            return '';
        }

        $mimeType = strtolower(trim(explode(';', $mimeType)[0]));

        return $mimeMap[$mimeType] ?? '';
    }


    /**
     * Проверка наличия бакета
     *
     * При ответе 403 метод возвращает true: бакет, скорее всего, существует,
     * но у текущих учётных данных нет прав на headBucket.
     *
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function bucketExists(?string $bucket = null): bool {

        $bucket = $bucket ?: $this->bucket;

        try {
            $this->executeWithRetry(function () use ($bucket) {
                return $this->client->headBucket(['Bucket' => $bucket]);
            });

            return true;

        } catch (S3Exception $e) {
            if ($this->isNotFound($e, ['NoSuchBucket', 'NotFound'])) {
                return false;
            }

            // 403 означает, что бакет, скорее всего, есть, но нет прав на headBucket
            if ($e->getStatusCode() === 403 ||
                in_array($e->getAwsErrorCode(), ['AccessDenied', 'Forbidden'], true)
            ) {
                return true;
            }

            throw $e;
        }
    }


    /**
     * Создание бакета
     *
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool - true, если бакет создан; false, если он уже существовал
     * @throws \Exception
     */
    public function createBucket(?string $bucket = null): bool {

        $bucket = $bucket ?: $this->bucket;

        try {
            $this->client->createBucket(['Bucket' => $bucket]);

            return true;

        } catch (S3Exception $e) {
            $code = $e->getAwsErrorCode();

            if (in_array($code, ['BucketAlreadyOwnedByYou', 'BucketAlreadyExists'], true)) {
                return false;
            }

            // AWS для регионов кроме us-east-1 требует LocationConstraint
            if (in_array($code, ['IllegalLocationConstraintException', 'InvalidLocationConstraint'], true)) {
                $this->client->createBucket([
                    'Bucket'                    => $bucket,
                    'CreateBucketConfiguration' => [
                        'LocationConstraint' => $this->region,
                    ],
                ]);

                return true;
            }

            throw $e;
        }
    }


    /**
     * Создание бакета, если его ещё нет
     *
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool - true, если бакет был создан
     * @throws \Exception
     */
    public function ensureBucket(?string $bucket = null): bool {

        $bucket = $bucket ?: $this->bucket;

        if ($this->bucketExists($bucket)) {
            return false;
        }

        return $this->createBucket($bucket);
    }


    /**
     * Проверка наличия файла (объекта)
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function fileExists(string $key, ?string $bucket = null): bool {

        try {
            $bucket = $bucket ?: $this->bucket;

            $this->executeWithRetry(function () use ($bucket, $key) {
                return $this->client->headObject([
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            });

            return true;

        } catch (S3Exception $e) {
            if ($this->isNotFound($e)) {
                return false;
            }

            throw $e;
        }
    }


    /**
     * Запись файла (объекта) в хранилище
     *
     * @param string      $key
     * @param string      $content
     * @param string|null $contentType
     * @param string|null $bucket      - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function writeFile(string $key, string $content, ?string $contentType = null, ?string $bucket = null): bool {

        $params = [
            'Bucket' => $bucket ?: $this->bucket,
            'Key'    => $key,
            'Body'   => $content,
        ];

        if ($contentType !== null && $contentType !== '') {
            $params['ContentType'] = $contentType;
        }

        $this->executeWithRetry(function () use ($params) {
            return $this->client->putObject($params);
        });

        return true;
    }


    /**
     * Загрузка файла (объекта) из локального файла
     * Без загрузки в память
     * @param string      $key
     * @param string      $path - путь к локальному файлу
     * @param string|null $contentType
     * @param string|null $bucket      - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function uploadFile(string $key, string $path, ?string $contentType = null, ?string $bucket = null): bool {

        if ( ! is_file($path) || ! is_readable($path)) {
            throw new \Exception("Файл не найден или недоступен для чтения: {$path}", 404);
        }

        $params = [
            'Bucket'     => $bucket ?: $this->bucket,
            'Key'        => $key,
            'SourceFile' => $path,
        ];

        if ($contentType !== null && $contentType !== '') {
            $params['ContentType'] = $contentType;
        }

        $this->executeWithRetry(function () use ($params) {
            return $this->client->putObject($params);
        });

        return true;
    }


    /**
     * Получение содержимого файла (объекта)
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return string|null - null, если файла нет
     * @throws \Exception
     */
    public function getContent(string $key, ?string $bucket = null): ?string {

        $bucket = $bucket ?: $this->bucket;

        try {
            $object = $this->executeWithRetry(function () use ($bucket, $key) {
                return $this->client->getObject([
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            });

        } catch (S3Exception $e) {
            if ($this->isNotFound($e)) {
                return null;
            }

            throw $e;
        }

        $body = $object['Body']->getContents();
        $size = strlen($body);

        if (isset($object['ContentLength']) && (int)$object['ContentLength'] !== $size) {
            throw new \Exception(
                "Размер в S3 (" . (int)$object['ContentLength'] . ") не совпадает с полученным размером ({$size})"
            );
        }

        return $body;
    }


    /**
     * Получение потока файла (объекта) без загрузки в память
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return StreamInterface|null - null, если файла нет
     * @throws \Exception
     */
    public function getStream(string $key, ?string $bucket = null): ?StreamInterface {

        $bucket = $bucket ?: $this->bucket;

        try {
            $object = $this->executeWithRetry(function () use ($bucket, $key) {
                return $this->client->getObject([
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            });

        } catch (S3Exception $e) {
            if ($this->isNotFound($e)) {
                return null;
            }

            throw $e;
        }

        $body = $object['Body'];

        if ( ! $body instanceof StreamInterface) {
            throw new \Exception("S3 вернул некорректный поток данных");
        }

        return $body;
    }


    /**
     * Скачивание файла (объекта) в локальный файл
     * Без загрузки в память
     * @param string      $key
     * @param string      $path
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool - false, если файла нет в S3
     * @throws \Exception
     */
    public function downloadFile(string $key, string $path, ?string $bucket = null): bool {

        $stream = $this->getStream($key, $bucket);

        if ($stream === null) {
            return false;
        }

        $handle = fopen($path, 'wb');

        if ($handle === false) {
            $stream->close();
            throw new \Exception("Не удалось открыть файл для записи: {$path}", 500);
        }

        try {
            while ( ! $stream->eof()) {
                $chunk = $stream->read(1048576);

                if ($chunk === '') {
                    break;
                }

                if (fwrite($handle, $chunk) === false) {
                    throw new \Exception("Не удалось записать данные в файл: {$path}", 500);
                }
            }

        } finally {
            fclose($handle);
            $stream->close();
        }

        return true;
    }


    /**
     * Информация о файле (объекте)
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return array<string, mixed>|null - null, если файла нет
     * @throws \Exception
     */
    public function getFileInfo(string $key, ?string $bucket = null): ?array {

        $bucket = $bucket ?: $this->bucket;

        try {
            $head = $this->executeWithRetry(function () use ($bucket, $key) {
                return $this->client->headObject([
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            });

        } catch (S3Exception $e) {
            if ($this->isNotFound($e)) {
                return null;
            }

            throw $e;
        }

        return [
            'bucket'       => $bucket,
            'key'          => $key,
            'size'         => (int)($head['ContentLength'] ?? 0),
            'content_type' => (string)($head['ContentType'] ?? ''),
            'last_modified' => $head['LastModified'] ?? null,
            'etag'         => trim((string)($head['ETag'] ?? ''), '"'),
            'metadata'     => (array)($head['Metadata'] ?? []),
        ];
    }


    /**
     * Постоянная публичная ссылка на файл (объект)
     *
     * Ссылка работает, только если объект доступен для чтения публично.
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return string
     */
    public function getPublicUrl(string $key, ?string $bucket = null): string {

        return $this->client->getObjectUrl($bucket ?: $this->bucket, $key);
    }


    /**
     * Временная подписанная публичная ссылка на файл (объект)
     *
     * @param string      $key
     * @param int         $expires - время жизни ссылки в секундах
     * @param string|null $bucket  - по умолчанию бакет из конфига
     * @return string
     * @throws \Exception
     */
    public function getPresignedUrl(string $key, int $expires = 3600, ?string $bucket = null): string {

        $expires = min(max(1, $expires), 604800);

        $command = $this->client->getCommand('GetObject', [
            'Bucket' => $bucket ?: $this->bucket,
            'Key'    => $key,
        ]);

        $request = $this->client->createPresignedRequest($command, "+{$expires} seconds");

        return (string)$request->getUri();
    }


    /**
     * Проверка, что файл (объект) доступен публично
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function isPublicFile(string $key, ?string $bucket = null): bool {

        try {
            $acl = $this->client->getObjectAcl([
                'Bucket' => $bucket ?: $this->bucket,
                'Key'    => $key,
            ]);

        } catch (S3Exception $e) {
            if ($this->isNotFound($e)) {
                return false;
            }

            throw $e;
        }

        foreach ($acl['Grants'] ?? [] as $grant) {
            $grantee = (array)($grant['Grantee'] ?? []);

            if (($grantee['URI'] ?? '') === 'http://acs.amazonaws.com/groups/global/AllUsers' &&
                ($grant['Permission'] ?? '') === 'READ'
            ) {
                return true;
            }
        }

        return false;
    }


    /**
     * Установка публичного или приватного доступа к файлу (объекту)
     *
     * @param string      $key
     * @param bool        $public - true: public-read, false: private
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function setPublicFile(string $key, bool $public = true, ?string $bucket = null): bool {

        $this->client->putObjectAcl([
            'Bucket' => $bucket ?: $this->bucket,
            'Key'    => $key,
            'ACL'    => $public ? 'public-read' : 'private',
        ]);

        return true;
    }


    /**
     * Удаление файла (объекта)
     *
     * @param string      $key
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function deleteFile(string $key, ?string $bucket = null): bool {

        $bucket = $bucket ?: $this->bucket;

        try {
            $this->executeWithRetry(function () use ($bucket, $key) {
                return $this->client->deleteObject([
                    'Bucket' => $bucket,
                    'Key'    => $key,
                ]);
            });

        } catch (S3Exception $e) {
            if ( ! $this->isNotFound($e)) {
                throw $e;
            }
        }

        return true;
    }


    /**
     * Копирование файла (объекта)
     *
     * @param string      $sourceKey
     * @param string      $destinationKey
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return bool
     * @throws \Exception
     */
    public function copyFile(string $sourceKey, string $destinationKey, ?string $bucket = null): bool {

        $bucket = $bucket ?: $this->bucket;

        $this->client->copyObject([
            'Bucket'     => $bucket,
            'Key'        => $destinationKey,
            'CopySource' => rawurlencode($bucket) . '/' . rawurlencode($sourceKey),
        ]);

        return true;
    }


    /**
     * Список ключей файлов (объектов) по префиксу
     *
     * @param string      $prefix
     * @param string|null $bucket - по умолчанию бакет из конфига
     * @return array<int, string>
     * @throws \Exception
     */
    public function listFiles(string $prefix = '', ?string $bucket = null): array {

        $bucket = $bucket ?: $this->bucket;
        $params = [
            'Bucket' => $bucket,
            'Prefix' => $prefix,
        ];

        $keys = [];

        do {
            $result = $this->client->listObjectsV2($params);

            foreach ($result['Contents'] ?? [] as $object) {
                $keys[] = (string)$object['Key'];
            }

            $params['ContinuationToken'] = $result['NextContinuationToken'] ?? null;

        } while ( ! empty($result['IsTruncated']) && ! empty($params['ContinuationToken']));

        return $keys;
    }


    /**
     * Проверка, что ошибка S3 означает отсутствие бакета или объекта
     *
     * @param S3Exception       $e
     * @param array<int, string> $errorCodes
     * @return bool
     */
    private function isNotFound(S3Exception $e, array $errorCodes = ['NoSuchKey', 'NotFound']): bool {

        return $e->getStatusCode() === 404 ||
            in_array($e->getAwsErrorCode(), $errorCodes, true);
    }


    /**
     * Выполнение операции S3 с повторами при временных ошибках
     *
     * @param callable $operation
     * @return mixed
     * @throws \Throwable
     */
    private function executeWithRetry(callable $operation): mixed {

        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();

            } catch (\Throwable $e) {
                if ($attempt >= 5 || ! $this->isRetryable($e)) {
                    throw $e;
                }

                $delay = min(30, 2 ** $attempt);
                $delay += random_int(0, 500) / 1000;

                usleep((int)round($delay * 1_000_000));
            }
        }
    }


    /**
     * Проверка, что ошибку S3 можно повторить
     *
     * @param \Throwable $e
     * @return bool
     */
    private function isRetryable(\Throwable $e): bool {

        if ($e instanceof S3Exception) {
            $status = (int)$e->getStatusCode();
            $code   = (string)$e->getAwsErrorCode();

            if (in_array($status, [429, 500, 502, 503, 504], true) ||
                in_array($code, [
                    'SlowDown',
                    'Throttling',
                    'ThrottlingException',
                    'TooManyRequestsException',
                    'RequestLimitExceeded',
                    'ServiceUnavailable',
                    'InternalError',
                    'RequestTimeout',
                    'RequestTimeoutException',
                ], true)
            ) {
                return true;
            }
        }

        return (bool)preg_match(
            '/slow down|throttl|too many requests|rate limit|timed? out|timeout|temporarily unavailable|connection reset/i',
            $e->getMessage()
        );
    }
}
