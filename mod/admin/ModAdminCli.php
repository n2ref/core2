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
     * Количество строк в таблицах *_files с разбивкой по годам создания связанных записей.
     *
     * @return string
     * @no_cron
     */
    public function countFilesRowsByYear(): string {

        try {
            $adapter = '';

            if ($this->config->database && ! empty($this->config->database->adapter)) {
                $adapter = (string)$this->config->database->adapter;
            }

            $isPgsql = stripos($adapter, 'Pgsql') !== false;
            $schema  = $isPgsql
                ? $this->db->fetchOne("SELECT current_schema()")
                : $this->db->fetchOne("SELECT DATABASE()");

            if ( ! $schema) {
                throw new \Exception("Не удалось определить активную базу данных");
            }

            $filesTables = $this->db->fetchCol(
                "SELECT table_name
                   FROM information_schema.tables
                  WHERE table_schema = ?
                    AND table_type = 'BASE TABLE'
                    AND table_name LIKE ?
                  ORDER BY table_name",
                [$schema, '%\\_files']
            );

            if (empty($filesTables)) {
                return "Таблицы *_files не найдены.";
            }

            $rowsByTable  = [];
            $totalsByYear = [];
            $notes        = [];

            foreach ($filesTables as $filesTable) {
                $baseTable = substr($filesTable, 0, -6);

                $columns = $this->db->fetchCol(
                    "SELECT column_name
                       FROM information_schema.columns
                      WHERE table_schema = ?
                        AND table_name = ?",
                    [$schema, $baseTable]
                );
                $columns = array_map('strtolower', $columns ?: []);

                if ( ! $columns) {
                    $notes[] = "{$filesTable}: связанная таблица {$baseTable} не найдена — пропущено";
                    continue;
                }

                $dateCol = null;
                if (in_array('date_created', $columns, true)) {
                    $dateCol = 'date_created';
                } elseif (in_array('date_add', $columns, true)) {
                    $dateCol = 'date_add';
                }

                if ( ! $dateCol) {
                    $notes[] = "{$filesTable}: в {$baseTable} нет поля с датой — пропущено";
                    continue;
                }

                $qFiles = $this->db->quoteIdentifier($filesTable);
                $qBase  = $this->db->quoteIdentifier($baseTable);
                $qId    = $this->db->quoteIdentifier('id');
                $qRef   = $this->db->quoteIdentifier('refid');
                $qDate  = $this->db->quoteIdentifier($dateCol);

                $yearExpr = $isPgsql
                    ? "EXTRACT(YEAR FROM r.{$qDate})"
                    : "YEAR(r.{$qDate})";

                $rows = $this->db->fetchAll(
                    "SELECT {$yearExpr} AS yr, COUNT(*) AS cnt
                       FROM {$qFiles} AS f
                       JOIN {$qBase} AS r ON r.{$qId} = f.{$qRef}
                      WHERE r.{$qDate} IS NOT NULL
                      GROUP BY {$yearExpr}
                      ORDER BY yr"
                );

                $byYear = [];

                foreach ($rows ?: [] as $row) {
                    $year = (int)$row['yr'];

                    if ($year <= 0) {
                        continue;
                    }

                    $count = (int)$row['cnt'];
                    $byYear[$year] = $count;
                    $totalsByYear[$year] = ($totalsByYear[$year] ?? 0) + $count;
                }

                $rowsByTable[$filesTable] = $byYear;
            }

            if (empty($rowsByTable)) {
                return implode("\n", $notes) ?: "Данных не найдено.";
            }

            $years = array_keys($totalsByYear);
            sort($years);

            $width = static function (string $str): int {
                return function_exists('mb_strwidth')
                    ? mb_strwidth($str, 'UTF-8')
                    : strlen($str);
            };

            $padLeft = static function (string $str, int $len) use ($width): string {
                return str_repeat(' ', max(0, $len - $width($str))) . $str;
            };

            $padRight = static function (string $str, int $len) use ($width): string {
                return $str . str_repeat(' ', max(0, $len - $width($str)));
            };

            $grandTotal = array_sum($totalsByYear);

            $tableWidth = $width('ИТОГО');
            foreach (array_keys($rowsByTable) as $table) {
                $tableWidth = max($tableWidth, $width($table));
            }

            $yearWidths = [];
            foreach ($years as $year) {
                $yearWidths[$year] = max(
                    strlen((string)$year),
                    strlen((string)$totalsByYear[$year])
                );
            }

            $totalWidth = max($width('Всего'), strlen((string)$grandTotal));

            $lines = [];
            if ($notes) {
                $lines[] = implode("\n", $notes);
                $lines[] = '';
            }

            $header = [$padRight('Таблица', $tableWidth)];
            foreach ($years as $year) {
                $header[] = $padLeft((string)$year, $yearWidths[$year]);
            }
            $header[] = $padLeft('Всего', $totalWidth);
            $lines[] = implode('  ', $header);

            foreach ($rowsByTable as $table => $byYear) {
                $line = [$padRight($table, $tableWidth)];
                $tableTotal = 0;

                foreach ($years as $year) {
                    $count = $byYear[$year] ?? 0;
                    $line[] = $padLeft((string)$count, $yearWidths[$year]);
                    $tableTotal += $count;
                }

                $line[] = $padLeft((string)$tableTotal, $totalWidth);
                $lines[] = implode('  ', $line);
            }

            $totalLine = [$padRight('ИТОГО', $tableWidth)];
            foreach ($years as $year) {
                $totalLine[] = $padLeft((string)$totalsByYear[$year], $yearWidths[$year]);
            }
            $totalLine[] = $padLeft((string)$grandTotal, $totalWidth);
            $lines[] = implode('  ', $totalLine);

            return implode("\n", $lines);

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
