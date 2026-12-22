<?php
namespace Core2;

require_once(__DIR__ . "/Common.php");
require_once(__DIR__ . "/Image.php");
require_once(__DIR__ . "/ClientS3.php");

use Laminas\Session\Container as SessionContainer;

/**
 *
 */
class File extends \Common {

    private const S3_THUMB_SUFFIX = '_thumb';

    private $content;
    private $resource;
    private $imgWidth = 80;
    private $imgHeight = 80;
    private $data = [];

    /**
     * File constructor.
     */
    public function __construct($res) {
        parent::__construct();
        $this->resource = $res;
    }

    /**
     *
     */
    public function dispatch() {

        header("Pragma: public");
        header("Expires: 0");
        header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
        header("Content-Transfer-Encoding: binary");

        echo $this->content;
    }

    private function getFileData($table, $id) {
        $quote_table       = $this->db->quoteIdentifier($table);
        $quote_table_files = $this->db->quoteIdentifier($table.'_files');
        $res2 = $this->db->fetchRow("SELECT `refid`,
                                            `filename`,
                                            `filesize`,
                                            `hash`,
                                            `type`,
                                            `fieldid`,
                                            `storage`
                                       FROM {$quote_table_files}
                                      WHERE id = ?", $id);
        if (!$res2) {
            throw new \Exception(404);
        }
        if (!$this->checkAcl($this->resource, 'read_all')) {
            if (!$this->checkAcl($this->resource, 'read_owner')) {
                throw new \Exception(911);
            } else {
                $res = $this->db->fetchRow("SELECT * FROM {$quote_table} WHERE `id` = ? LIMIT 1", $res2['refid']);
                if (!$res || !isset($res['author']) || $this->auth->NAME !== $res['author']) {
                    throw new \Exception(911);
                }
            }
        }
        $this->data = $res2;
    }

    public function getData() {
        return $this->data;
    }


    /**
     * Обработка запроса на получение содержимого файла из хранилища
     * @param string $table
     * @param int    $id - id файла
     * @throws \Exception
     */
    public function handleFile($table, $id) {

        $this->getFileData($table, $id);
        $res2 = $this->data;

        $image = new Image();
        if ($image->isImage($res2['type'])) {
            if (!$image->checkGD()) {
                throw new \Exception("GD not installed", 500);
            }
        }

        $content = $this->getContent($table, $id);

        if ( ! $content) {
            throw new \Exception('Download error!', 400);
        }

        $filename_encode = rawurlencode($res2['filename']);

        header("Content-Type: application/download");
        header("Content-Disposition: filename=\"{$res2['filename']}\"; filename*=utf-8''{$filename_encode}");
        header("Content-Type: " . $res2['type']);
        header('Content-Length: ' . $res2['filesize']);

        $this->content = $content;
    }


    /**
     * Клиент S3 или null, если S3 не настроен
     * @return ClientS3|null
     */
    private function getS3Client(): ?ClientS3 {

        try {
            return new ClientS3();

        } catch (\Exception $e) {
            return null;
        }
    }


    /**
     * Разбор значения поля storage: "S3|bucket|key"
     * (с поддержкой старого формата "S3|bucket|a|b|c")
     * @param string $storage
     * @return array|null
     */
    private static function parseStorage(string $storage): ?array {

        $s = explode("|", $storage);

        if (($s[0] ?? '') !== 'S3' || empty($s[1]) || empty($s[2])) {
            return null;
        }

        $key = $s[2];
        if (isset($s[3], $s[4])) {
            $key .= "|{$s[3]}|{$s[4]}";
        }

        return [
            'bucket' => $s[1],
            'key'    => self::normalizeStorageKey($key),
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
    private static function normalizeStorageKey(string $key): string {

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
     * @param $table
     * @param $id
     * @return mixed
     * @throws \Exception
     */
    public function getContent($table, $id) {

        $quote_table_files = $this->db->quoteIdentifier($table . '_files');
        $content           = $this->db->fetchRow("
            SELECT `content`, 
                   `storage`, 
                   `hash` 
            FROM {$quote_table_files} 
            WHERE id = ?
        ", $id);

        if ($content['storage']) {
            $storage = self::parseStorage($content['storage']);

            if ($storage) {
                // Check S3 Storage
                $client = $this->getS3Client();

                if ( ! $client) {
                    throw new \Exception("S3 settings not found", 404);
                }

                try {
                    $body = $client->getContent($storage['key'], $storage['bucket']);

                    if ($body !== null) {
                        return $body;
                    }

                    // Объекта content в S3 нет (например, старый storage указывал на thumb):
                    // используем content из БД, если он сохранён
                    if ( ! empty($content['content'])) {
                        return $content['content'];
                    }

                    throw new \Exception("S3 object not found");

                } catch (\Exception $e) {
                    $this->log->error("S3 error", $e);
                    throw new \Exception($e->getMessage());
                }
            }
        }

        return $content['content'];
    }

    /**
     * тамбнэйлы файлов
     * @param string $table
     * @param int    $id
     * @throws \Exception
     */
    public function handleThumb($table, int $id) {
        $this->getThumb($table, $id);
        $res2 = $this->data;

        header("Content-type: {$res2['type']}");
        header("Content-Disposition: filename=\"{$res2['filename']}\"");

        if ( ! empty($res2['hash'])) {
            $etagHeader = (isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : false);

            header("Etag: {$res2['hash']}");
            header('Cache-Control: public');

            //check if page has changed. If not, send 304 and exit
            if ($etagHeader == $res2['hash']) {
                header("HTTP/1.1 304 Not Modified");
            }
        }
    }


    /**
     * @param string $table
     * @param int    $id
     * @return string
     * @throws \Exception
     */
    public function getThumb(string $table, int $id): string {

        $this->getFileData($table, $id);
        $quote_table_files = $this->db->quoteIdentifier($table . '_files');
        $thumb             = $this->db->fetchOne("SELECT `thumb` FROM {$quote_table_files} WHERE id = ?", $id);

        //Если задан размер тамбнейла или если тамбнейла нет в базе
        if (empty($_GET['size'])) {
            // Старые записи: тамбнейл лежит в базе
            if ( ! empty($thumb)) {
                $this->content = $thumb;

                return $this->content;
            }

            // Новые записи: тамбнейл лежит в S3 рядом с content
            $thumb_s3 = $this->getThumbFromS3($table);
            if ($thumb_s3 !== null) {
                $this->content = $thumb_s3;

                return $this->content;
            }
        }

        // Генерируем из оригинала (в т.ч. для старых записей)
        $content = $this->getContent($table, $id);
        ob_start();
        $image = new Image();
        $image->outStringResized($content, $this->data['type'], $this->imgWidth, $this->imgHeight);
        $this->content = ob_get_clean();

        // Сохраняем сгенерированный тамбнейл туда же, где хранится content
        if (empty($_GET['size']) && $this->content !== '') {
            $this->saveThumb($table, $id, $this->content);
        }

        return $this->content;
    }


    /**
     * Сохранение тамбнейла в S3 или БД (туда же, где хранится content)
     *
     * @param string $table
     * @param int    $id
     * @param string $content
     * @return void
     * @throws \Exception
     */
    private function saveThumb(string $table, int $id, string $content): void {

        $storage = self::parseStorage((string)($this->data['storage'] ?? ''));

        if ($storage) {
            $client = $this->getS3Client();
            if ( ! $client) {
                throw new \Exception("S3 settings not found", 404);
            }

            $client->writeFile(
                $client->buildThumbKey($storage['key']),
                $content,
                null,
                $storage['bucket']
            );

            return;
        }

        $this->db->update(
            $table . '_files',
            ['thumb' => $content],
            $this->db->quoteInto('id = ?', $id)
        );
    }


    /**
     * Тамбнейл из S3 или null, если объекта нет
     * @param string $table
     * @return string|null
     * @throws \Exception
     */
    private function getThumbFromS3(string $table): ?string {

        $storage = self::parseStorage((string)($this->data['storage'] ?? ''));

        $client = $this->getS3Client();
        if ( ! $client) {
            return null;
        }

        if ($storage) {
            $bucket   = $storage['bucket'];
            $baseKeys = [$storage['key']];

        } else {
            // Запись без content в S3: ключ строим по таблице/refid/hash,
            // как это делает миграция файлов в S3
            $hash = trim((string)($this->data['hash'] ?? ''));
            if ($hash === '') {
                return null;
            }

            $bucket    = $client->getBucket();
            $newKey    = $client->buildFileKey(
                $table,
                $this->data['refid'],
                $hash,
                (string)($this->data['filename'] ?? ''),
                (string)($this->data['type'] ?? ''),
                $this->getRelatedTimestamp($table, $this->data['refid'])
            );

            // Новый формат ключа, затем старые варианты для совместимости
            $baseKeys = [
                $newKey,
                "{$table}/{$this->data['refid']}/{$hash}",
                "{$table}_files/{$this->data['refid']}/{$hash}",
            ];
        }

        $thumbKeys = [];
        foreach ($baseKeys as $baseKey) {
            // Новый формат: <key>_thumb.<ext>
            $thumbKeys[] = $client->buildThumbKey($baseKey);
            // Старый формат: <key>_thumb (без расширения после суффикса)
            $thumbKeys[] = $baseKey . self::S3_THUMB_SUFFIX;
        }
        $thumbKeys = array_values(array_unique($thumbKeys));

        try {
            foreach ($thumbKeys as $thumbKey) {
                $thumb = $client->getContent($thumbKey, $bucket);

                if ($thumb !== null) {
                    return $thumb;
                }
            }

            // Объекта нет — сгенерируем тамбнейл на лету
            return null;

        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
    }


    /**
     * Timestamp даты создания объекта связанной таблицы по refid
     *
     * @param string $table
     * @param mixed  $refid
     * @return int|null
     */
    private function getRelatedTimestamp(string $table, $refid): ?int {

        if ($refid === null || $refid === '') {
            return null;
        }

        try {
            $quotedTable = $this->db->quoteIdentifier($table);
            $quotedId    = $this->db->quoteIdentifier('id');
            $row = $this->db->fetchRow(
                "SELECT * FROM {$quotedTable} WHERE {$quotedId} = ? LIMIT 1",
                $refid
            );

        } catch (\Exception $e) {
            return null;
        }

        if ( ! $row) {
            return null;
        }

        $value = null;

        foreach (['date_created', 'date_add'] as $column) {
            if ( ! empty($row[$column])) {
                $value = $row[$column];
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
     * @param string $thumbName
     * @throws \Exception
     * @throws \Zend_Exception
     */
    public function handleFileTemp(string $thumbName) {
        $config     = Registry::get('config');
        $sid        = SessionContainer::getDefaultManager()->getId();
        $upload_dir = "{$config->temp}/core_sessions/{$sid}";
        $fname      = "{$upload_dir}/thumbnail/{$thumbName}";
        if ( ! is_file($fname)) {
            throw new \Exception(404);
        }
        if (phpversion('tidy') < 5.3) {
            $temp = explode('.', $_GET['tfile']);
            if (empty($temp[1]) || $temp[1] == 'jpg') {
                $temp[1] = 'jpeg';
            }
            $mime = 'image/' . $temp[1];
        } else {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $fname);
        }
        header("Content-Type: $mime");
        header('Content-Length: ' . filesize($fname));

        $this->content = file_get_contents($fname);
    }

    /**
     * Получаем список файлов, связанных с оъектом
     *
     * @param $table - название таблицы объекта
     * @param $id
     * @param $filed
     * @return array
     * @throws \Exception
     */
    public function handleFileList($table, $id, $filed) {

        $quote_table_files = $this->db->quoteIdentifier($table . '_files');
        $SQL = "SELECT `id`, 
                        `refid`,
                        `filename`,
                        `filesize`,
                        `hash`,
                        `type`,
                        `fieldid`,
                        `storage` 
            FROM {$quote_table_files} 
            WHERE refid = ?";
        $arr = array($id);
        if ($filed) {
            $SQL .= ' AND fieldid = ?';
            $arr[] = $filed;
        }
        $res = $this->db->fetchAll($SQL, $arr);

        if (str_contains($this->resource, '_')) {
            [$module, $action] = explode("_", $this->resource);
        } else {
            $module = $this->resource;
            $action = 'index';
        }

        $image = new Image();

        $base_urn = $action == 'index'
            ? "index.php?module=$module"
            : "index.php?module=$module&action=$action";

        foreach ($res as $key => $value) {
            $type2 = explode("/", $value['type']);
            $type2 = $type2[1];

            $file = new \stdClass();
            $file->name 		= $value['filename'];
            $file->size 		= (int)$value['filesize'];
            if ($image->isImage($value['type'])) {
                if (!$image->checkGD()) {
                    throw new \Exception("GD not installed", 500);
                }
                $file->thumbnail_url = "{$base_urn}&filehandler=$table&thumbid=" . $value['id'];
            }
            else {
                //$file->thumbnail_url = THEME . "/filetypes/pdf.gif";
            }
            $file->url 			= "{$base_urn}&filehandler=$table&fileid=" . $value['id'];
            $file->delete_url 	= "{$base_urn}&filehandler=$table&fileid=" . rawurlencode($value['filename']);
            $file->delete_type 	= 'DELETE';
            $file->delete_id 	= $value['id'];
            $file->type 		= $value['type'];
            $file->hash 		= $value['hash'];
            $file->id_hash 		= $value['id'] . $value['hash'] . '.' . ($type2 == 'jpeg' ? 'jpg' : $type2);
            $res[$key] 			= $file;
        }
        return $res;
    }

    /**
     * @param $size
     */
    public function setThumbSize($size) {
        $size = explode("x", $size);
        $width = (int)$size[0];
        $height = (int)$size[1];
        if ($width) $this->imgWidth = $width;
        if ($height) $this->imgHeight = $height;
    }
}