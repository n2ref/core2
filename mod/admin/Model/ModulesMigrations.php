<?php
namespace Core2\Model;

/**
 * Модель таблицы учёта применённых миграций модулей core_modules_migrations.
 */
class ModulesMigrations extends \Zend_Db_Table_Abstract {

    protected $_name    = 'core_modules_migrations';
    protected $_primary = 'id';


    /**
     * Возвращает идентификаторы применённых миграций модуля в порядке применения.
     *
     * @param string $module_id Идентификатор модуля
     * @return array
     */
    public function getApplied(string $module_id): array {

        $select = $this->select()
            ->from($this->_name, ['migration'])
            ->where('module_id = ?', $module_id)
            ->order('id');

        $rows = $this->fetchAll($select);

        $result = [];
        foreach ($rows as $row) {
            $result[] = $row->migration;
        }

        return $result;
    }


    /**
     * Проверяет, применена ли миграция модуля.
     *
     * @param string $module_id Идентификатор модуля
     * @param string $migration Идентификатор миграции
     * @return bool
     */
    public function isApplied(string $module_id, string $migration): bool {

        $select = $this->select()
            ->from($this->_name, ['id'])
            ->where('module_id = ?', $module_id)
            ->where('migration = ?', $migration)
            ->limit(1);

        return (bool)$this->fetchRow($select);
    }


    /**
     * Добавляет запись о применённой миграции.
     *
     * @param string $module_id Идентификатор модуля
     * @param string $version   Версия модуля на момент применения
     * @param string $migration Идентификатор миграции
     * @return int
     */
    public function addMigration(string $module_id, string $version, string $migration): int {

        return (int)$this->insert([
            'module_id' => $module_id,
            'version'   => $version,
            'migration' => $migration,
        ]);
    }


    /**
     * Удаляет запись об откаченной миграции.
     *
     * @param string $module_id Идентификатор модуля
     * @param string $migration Идентификатор миграции
     * @return int
     */
    public function deleteMigration(string $module_id, string $migration): int {

        return (int)$this->delete([
            'module_id = ?' => $module_id,
            'migration = ?' => $migration,
        ]);
    }


    /**
     * Возвращает список идентификаторов модулей, у которых есть записи о миграциях.
     *
     * @return array
     */
    public function getModuleIds(): array {

        $select = $this->select()
            ->from($this->_name, ['module_id' => new \Zend_Db_Expr('DISTINCT module_id')])
            ->order('module_id');

        $rows   = $this->fetchAll($select);
        $result = [];
        foreach ($rows as $row) {
            $result[] = $row->module_id;
        }

        return $result;
    }
}
