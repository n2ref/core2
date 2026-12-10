<?php

/**
 *
 */
class Core_Db_Adapter_Pdo_Mysql extends Zend_Db_Adapter_Pdo_Mysql {

    /**
     * Current Transaction Level
     *
     * @var int
     */
    protected $_transactionLevel = 0;

    /**
     * Зависимые соединения, привязанные к текущей транзакции
     *
     * @var Core_Db_Adapter_Pdo_Mysql[]
     */
    protected array $_dependentAdapters = [];

    /**
     * Зависимые соединения, объявленные для этого основного соединения
     *
     * @var Core_Db_Adapter_Pdo_Mysql[]
     */
    protected array $_declaredDependents = [];

    /**
     * Основное соединение для зависимого адаптера
     *
     * @var Core_Db_Adapter_Pdo_Mysql|null
     */
    protected ?self $_mainAdapter = null;

    /**
     * @var bool
     */
    protected bool $_suppressDependencyReattach = false;

    /**
     * Сессионные запросы, которые нужно выполнить после каждого подключения
     *
     * @var array<int, array{0: string, 1: array}>
     */
    protected array $_sessionStatements = [];

    /**
     * @var Core_Db_Adapter_Pdo_Mysql[]
     */
    private static array $_activeAdapters = [];

    /**
     * @var Core_Db_Adapter_Pdo_Mysql[]
     */
    private static array $_allDeclaredDependents = [];

    /**
     * @var Core_Db_Adapter_Pdo_Mysql[]
     */
    private static array $_allAdapters = [];


    /**
     * Begin new DB transaction for connection
     * @return Core_Db_Adapter_Pdo_Mysql
     * @throws Throwable
     */
    public function beginTransaction() {

        if ($this->_transactionLevel === 0) {
            if ( ! $this->isConnectionAlive()) {
                $this->_suppressDependencyReattach = true;
                $this->closeConnection();
                $this->getConnection();
                $this->_suppressDependencyReattach = false;
            }

            parent::beginTransaction();
            self::registerActive($this);

            if ( ! $this->isDependent()) {
                try {
                    foreach ($this->_declaredDependents as $dependent_adapter) {
                        if ($dependent_adapter !== $this) {
                            $this->attachDependent($dependent_adapter);
                        }
                    }
                } catch (\Throwable $e) {
                    foreach ($this->_dependentAdapters as $dependent_adapter) {
                        try {
                            $dependent_adapter->rollbackAll();
                        } catch (\Throwable $ignored) {
                        }
                    }
                    $this->_dependentAdapters = [];

                    try {
                        parent::rollBack();
                    } catch (\Throwable $ignored) {
                    }

                    self::unregisterActive($this);
                    throw $e;
                }
            }
        }

        $this->_transactionLevel++;

        if ($this->isDependent() &&
            $this->_mainAdapter &&
            $this->_mainAdapter->getTransactionLevel() > 0
        ) {
            $this->_mainAdapter->attachDependent($this);
        }

        return $this;
    }


    /**
     * Commit DB transaction
     * @return Core_Db_Adapter_Pdo_Mysql
     * @throws Throwable
     */
    public function commit() {

        if ($this->_transactionLevel === 1) {
            $dependent_adapters       = $this->_dependentAdapters;
            $this->_dependentAdapters = [];

            try {
                $conn = $this->getConnection();
                if ($conn && $conn->inTransaction()) {
                    parent::commit();
                }

                foreach ($dependent_adapters as $dependent_adapter) {
                    try {
                        $dependent_adapter->commitAll();
                    } catch (\Throwable $e) {
                        error_log("Dependent transaction commit failed: " . $e->getMessage());
                    }
                }

            } catch (\Throwable $e) {
                foreach ($dependent_adapters as $dependent_adapter) {
                    try {
                        $dependent_adapter->rollbackAll();
                    } catch (\Throwable $ignored) {
                    }
                }

                throw $e;

            } finally {
                $this->_transactionLevel = 0;
                self::unregisterActive($this);
            }

        } elseif ($this->_transactionLevel > 1) {
            $this->_transactionLevel--;
        }

        return $this;
    }


    /**
     * Rollback DB transaction
     * @return Core_Db_Adapter_Pdo_Mysql
     */
    public function rollBack() {

        if ($this->_transactionLevel === 1) {
            $dependent_adapters       = $this->_dependentAdapters;
            $this->_dependentAdapters = [];

            try {
                foreach ($dependent_adapters as $dependent_adapter) {
                    try {
                        $dependent_adapter->rollbackAll();
                    } catch (\Throwable $e) {
                        error_log("Dependent transaction rollBack failed: " . $e->getMessage());
                    }
                }

                $conn = $this->getConnection();
                if ($conn && $conn->inTransaction()) {
                    parent::rollBack();
                }

            } finally {
                $this->_transactionLevel = 0;
                self::unregisterActive($this);
            }

        } elseif ($this->_transactionLevel > 1) {
            $this->_transactionLevel--;
        }

        return $this;
    }


    /**
     * Полный коммит всех вложенных уровней транзакции
     * @return void
     * @throws Throwable
     */
    public function commitAll(): void {

        while ($this->_transactionLevel > 0) {
            $this->commit();
        }
    }


    /**
     * Полный откат всех вложенных уровней транзакции
     *
     * @return void
     */
    public function rollbackAll(): void {

        while ($this->_transactionLevel > 0) {
            $this->rollBack();
        }
    }


    /**
     * Get adapter transaction level state. Return 0 if all transactions are complete
     * @return int
     */
    public function getTransactionLevel() {

        return $this->_transactionLevel;
    }


    /**
     * Признак того, что соединение является зависимым
     * @return bool
     */
    public function isDependent(): bool {

        return $this->_mainAdapter !== null;
    }


    /**
     * Объявление зависимого соединения для основного соединения
     * @param \Zend_Db_Adapter_Abstract $dependent
     * @param \Zend_Db_Adapter_Abstract $main
     * @return bool
     * @throws Throwable
     */
    public static function declareDependent(\Zend_Db_Adapter_Abstract $dependent, \Zend_Db_Adapter_Abstract $main): bool {

        if ( ! $dependent instanceof self ||
             ! $main instanceof self ||
             $dependent === $main ||
             $main->isDependent()
        ) {
            return false;
        }

        if ($dependent->_mainAdapter && $dependent->_mainAdapter !== $main) {
            $dependent->_mainAdapter->detachDeclaredDependent($dependent);
        }

        $dependent->_mainAdapter = $main;
        $main->attachDeclaredDependent($dependent);

        if ( ! in_array($dependent, self::$_allDeclaredDependents, true)) {
            self::$_allDeclaredDependents[] = $dependent;
        }

        if ($main->getTransactionLevel() > 0) {
            $main->attachDependent($dependent);
        }

        return true;
    }


    /**
     * Force the connection to close.
     * @return void
     */
    public function closeConnection(): void {

        $this->disconnect();
    }


    /**
     * Переподключение и восстановление зависимости от основной транзакции
     * @return void
     * @throws Throwable
     */
    protected function _connect() {

        $was_connected = $this->isConnected();

        parent::_connect();

        if ( ! $was_connected) {
            $this->applySessionStatements();

            if ( ! $this->_suppressDependencyReattach &&
                 $this->_mainAdapter &&
                 $this->_mainAdapter->getTransactionLevel() > 0
            ) {
                $this->_mainAdapter->attachDependent($this);
            }
        }
    }


    /**
     * Установка сессионных запросов, выполняемых после каждого подключения
     * @param array<int, array{0: string, 1: array}> $statements
     * @return void
     */
    public function setSessionStatements(array $statements): void {

        $this->_sessionStatements = $statements;

        if ($this->isConnected()) {
            $this->applySessionStatements();
        }
    }


    /**
     * Выполнение сессионных запросов
     * @return void
     */
    private function applySessionStatements(): void {

        if ( ! $this->_connection || empty($this->_sessionStatements)) {
            return;
        }

        foreach ($this->_sessionStatements as [$sql, $bind]) {
            $stmt = $this->_connection->prepare($sql);
            $stmt->execute($bind);
        }
    }


    /**
     * Проверка живости соединения
     * @return bool
     */
    private function isConnectionAlive(): bool {

        if ( ! $this->isConnected()) {
            return false;
        }

        try {
            $this->getConnection()->query('SELECT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Закрывает соединение, сохраняя объявленные зависимости
     * @return void
     */
    public function disconnect(): void {

        $dependent_adapters       = $this->_dependentAdapters;
        $this->_dependentAdapters = [];

        foreach ($dependent_adapters as $dependent_adapter) {
            try {
                $dependent_adapter->rollbackAll();
            } catch (\Throwable $ignored) {
            }
        }

        $this->_transactionLevel = 0;
        self::unregisterActive($this);

        parent::closeConnection();
    }


    /**
     * Регистрация созданного адаптера
     * @param Core_Db_Adapter_Pdo_Mysql $adapter
     * @return void
     */
    public static function registerAdapter(self $adapter): void {

        if ( ! in_array($adapter, self::$_allAdapters, true)) {
            self::$_allAdapters[] = $adapter;
        }
    }


    /**
     * Сброс состояния всех адаптеров
     * @return void
     */
    public static function resetConnections(): void {

        $adapters = self::$_allAdapters;

        foreach (self::$_activeAdapters as $active_adapter) {
            if ( ! in_array($active_adapter, $adapters, true)) {
                $adapters[] = $active_adapter;
            }
        }

        foreach (self::$_allDeclaredDependents as $dependent_adapter) {
            if ( ! in_array($dependent_adapter, $adapters, true)) {
                $adapters[] = $dependent_adapter;
            }
            if ($dependent_adapter->_mainAdapter &&
                ! in_array($dependent_adapter->_mainAdapter, $adapters, true)
            ) {
                $adapters[] = $dependent_adapter->_mainAdapter;
            }
        }

        self::$_activeAdapters = [];

        foreach ($adapters as $adapter) {
            $adapter->disconnect();
        }
    }


    /**
     * Откат всех активных транзакций
     * @return void
     */
    public static function rollbackActive(): void {

        $adapters             = self::$_activeAdapters;
        self::$_activeAdapters = [];

        foreach ($adapters as $adapter) {
            try {
                $adapter->rollbackAll();
            } catch (\Throwable $e) {
                error_log("Transaction cleanup rollback failed: " . $e->getMessage());
            }
        }

        foreach (self::$_allDeclaredDependents as $dependent_adapter) {
            $dependent_adapter->_transactionLevel  = 0;
            $dependent_adapter->_dependentAdapters = [];
        }
    }


    /**
     * Привязка зависимого соединения к текущей транзакции
     * @param Core_Db_Adapter_Pdo_Mysql $dependent
     * @return void
     * @throws Throwable
     */
    private function attachDependent(self $dependent): void {

        if ($dependent === $this) {
            return;
        }

        if ($dependent->getTransactionLevel() === 0) {
            $dependent->beginTransaction();
        }

        if ( ! in_array($dependent, $this->_dependentAdapters, true)) {
            $this->_dependentAdapters[] = $dependent;
        }
    }


    /**
     * @param Core_Db_Adapter_Pdo_Mysql $dependent
     * @return void
     */
    private function detachDependent(self $dependent): void {

        $this->_dependentAdapters = array_values(array_filter(
            $this->_dependentAdapters,
            fn($item) => $item !== $dependent
        ));
    }


    /**
     * @param Core_Db_Adapter_Pdo_Mysql $dependent
     * @return void
     */
    private function attachDeclaredDependent(self $dependent): void {

        if ( ! in_array($dependent, $this->_declaredDependents, true)) {
            $this->_declaredDependents[] = $dependent;
        }
    }


    /**
     * @param Core_Db_Adapter_Pdo_Mysql $dependent
     * @return void
     */
    private function detachDeclaredDependent(self $dependent): void {

        $this->_declaredDependents = array_values(array_filter(
            $this->_declaredDependents,
            fn($item) => $item !== $dependent
        ));

        $this->detachDependent($dependent);
    }


    /**
     * @param Core_Db_Adapter_Pdo_Mysql $adapter
     * @return void
     */
    private static function registerActive(self $adapter): void {

        if ( ! in_array($adapter, self::$_activeAdapters, true)) {
            self::$_activeAdapters[] = $adapter;
        }
    }


    /**
     * @param Core_Db_Adapter_Pdo_Mysql $adapter
     * @return void
     */
    private static function unregisterActive(self $adapter): void {

        self::$_activeAdapters = array_values(array_filter(
            self::$_activeAdapters,
            fn($item) => $item !== $adapter
        ));
    }
}
