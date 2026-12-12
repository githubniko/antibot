<?php

namespace WAFSystem;

/**
 * Межпроцессная блокировка локального файла через flock().
 * PID в файле служит только для диагностики, а не для определения владельца.
 * Lock-файлы не удаляются: удаление/подмена файла нарушает взаимное исключение.
 * Все участники должны использовать flock() на одном и том же файле.
 */
class Lock
{
    /** @var string Путь к постоянному локальному lock-файлу. */
    private $lockFilePath;
    /** @var resource|null Дескриптор удерживаемой блокировки. */
    private $lockHandle = null;
    /** @var int Глубина вложенного захвата этим объектом. */
    private $lockCount = 0;
    /** @var int|null Режим внешнего захвата; вложенные чтения не ослабляют LOCK_EX. */
    private $lockMode = null;
    /** @var int PID процесса, которому принадлежит состояние объекта. */
    private $pid;
    /** @var bool Ждать освобождения или выполнить одну попытку. */
    private $isBlocking;
    /** @var float Максимальное ожидание Lock() в секундах. */
    private $maxWait;

    /**
     * Создаёт каталог блокировки, но не захватывает ресурс.
     * @param string $lockFilePath Путь к локальному файлу в доверенном каталоге.
     * @param bool $isBlocking true — ждать до maxWait, false — одна попытка.
     * @param int|float $maxWait Неотрицательный таймаут в секундах.
     * @throws \InvalidArgumentException При некорректных аргументах.
     * @throws \RuntimeException При ошибке создания каталога.
     */
    public function __construct($lockFilePath, $isBlocking = true, $maxWait = 5)
    {
        if (!is_string($lockFilePath) || trim($lockFilePath) === ''
            || strpos($lockFilePath, "\0") !== false || strpos($lockFilePath, '://') !== false) {
            throw new \InvalidArgumentException('A local lock file path is required.');
        }
        $this->maxWait = $this->validateTimeout($maxWait);
        $this->lockFilePath = $lockFilePath;
        $this->pid = getmypid();
        $this->isBlocking = (bool)$isBlocking;
        $dir = dirname($lockFilePath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create lock directory: ' . $dir);
        }
    }

    /**
     * Ждёт освобождения, не удерживая блокировку после проверки.
     * Результат — снимок состояния, не разрешение на защищённую операцию:
     * перед такой операцией всё равно нужен Lock(). При timeout=0 проверяет один раз.
     * @param int|float $timeout Максимальное ожидание в секундах.
     * @param int $checkInterval Положительный интервал опроса в микросекундах.
     * @return bool false при истечении таймаута.
     * @throws \RuntimeException При ошибке открытия/проверки файла.
     */
    public function waitForUnlock($timeout = 5, $checkInterval = 100000)
    {
        $timeout = $this->validateTimeout($timeout);
        if (!is_int($checkInterval) || $checkInterval <= 0) {
            throw new \InvalidArgumentException('checkInterval must be a positive integer.');
        }
        $deadline = $this->now() + $timeout;
        do {
            if (!$this->isLockedByOtherProcess()) return true;
            if (!$this->pauseUntil($deadline, $checkInterval)) return false;
        } while (true);
    }

    /**
     * Захватывает блокировку; повторный захват этим объектом увеличивает счётчик.
     * Обе ветки используют LOCK_NB: блокирующая повторяет попытки до maxWait,
     * неблокирующая сразу возвращает false при занятости.
     * @return bool false при занятости в неблокирующем режиме.
     * @throws \RuntimeException При таймауте ожидания, ошибках flock или записи PID.
     */
    public function Lock()
    {
        return $this->acquire(LOCK_EX);
    }

    /**
     * Общая блокировка: допускает других читателей, исключает писателей.
     * Внутри собственного LOCK_EX увеличивает глубину без понижения режима.
     * @return bool false при занятости в неблокирующем режиме.
     */
    public function LockShared()
    {
        return $this->acquire(LOCK_SH);
    }

    /**
     * SH -> EX запрещён: вызывающий код должен освободить SH и заново
     * захватить EX с повторной проверкой данных, либо сразу использовать EX.
     * @throws \LogicException При попытке повысить вложенную блокировку.
     */
    private function acquire($mode)
    {
        $this->synchronizeProcess();
        if ($this->lockCount > 0) {
            if ($this->lockMode === LOCK_SH && $mode === LOCK_EX) {
                throw new \LogicException('Cannot upgrade a shared lock; acquire an exclusive lock before reading.');
            }
            $this->lockCount++;
            return true;
        }
        $handle = $this->openHandle();
        $keepHandle = false;
        $deadline = $this->now() + $this->maxWait;
        try {
            do {
                if ($this->tryAcquire($handle, $mode)) {
                    $pid = (string)$this->pid;
                    // Shared readers must never modify the diagnostic metadata.
                    if ($mode === LOCK_EX && (!@ftruncate($handle, 0) || !@rewind($handle)
                        || @fwrite($handle, $pid) !== strlen($pid) || !@fflush($handle))) {
                        throw new \RuntimeException('Failed to write lock metadata: ' . $this->lockFilePath);
                    }
                    $this->lockHandle = $handle;
                    $this->lockCount = 1;
                    $this->lockMode = $mode;
                    $keepHandle = true;
                    return true;
                }
                if (!$this->isBlocking) return false;
                if (!$this->pauseUntil($deadline, 100000)) {
                    // Старые вызывающие места не проверяют результат Lock().
                    // Исключение не позволит им продолжить запись без блокировки.
                    throw new \RuntimeException('Lock acquisition timed out: ' . $this->lockFilePath);
                }
            } while (true);
        } finally {
            // Закрытие также освобождает flock при исключении после захвата.
            if (!$keepHandle) fclose($handle);
        }
    }

    /**
     * Уменьшает счётчик; последний Unlock освобождает дескриптор и блокировку.
     * PID может остаться в файле: это диагностическая информация, не состояние lock.
     * @throws \RuntimeException При ошибке освобождения ресурса.
     */
    public function Unlock()
    {
        $this->synchronizeProcess();
        if ($this->lockCount <= 0) return;
        if (--$this->lockCount > 0) return;
        $handle = $this->lockHandle;
        $this->lockHandle = null;
        $this->lockMode = null;
        try {
            if (!@flock($handle, LOCK_UN)) {
                throw new \RuntimeException('Failed to unlock: ' . $this->lockFilePath);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return bool Удерживает ли блокировку именно этот объект в текущем процессе. */
    public function isOwnedByUs()
    {
        $this->synchronizeProcess();
        return $this->lockCount > 0;
    }

    /**
     * Проверяет занятость пробным LOCK_EX | LOCK_NB, не читая PID и возраст файла.
     * Другой объект того же процесса также считается отдельным участником.
     * При отсутствии файла создаёт постоянный lock-файл без удаления после проверки.
     * @return bool true — занято, false — свободно или принадлежит этому объекту.
     * @throws \RuntimeException Если состояние определить не удалось.
     */
    public function isLockedByOtherProcess()
    {
        if ($this->isOwnedByUs()) return false;
        $handle = $this->openHandle();
        try {
            return !$this->tryAcquire($handle);
        } finally {
            // Успешная пробная блокировка освобождается закрытием дескриптора.
            fclose($handle);
        }
    }

    /**
     * Открывает локальный lock-файл без усечения. Ошибка не означает «свободно».
     * Каталог должен быть доверенным; внешнее удаление/подмена lock-файлов запрещено.
     * @return resource
     * @throws \RuntimeException При невозможности открыть файл.
     */
    private function openHandle()
    {
        $handle = @fopen($this->lockFilePath, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Failed to open lock file: ' . $this->lockFilePath);
        }
        return $handle;
    }

    /**
     * Одна попытка захвата: отличает штатную занятость от ошибки flock().
     * @param resource $handle
     * @return bool
     * @throws \RuntimeException При ошибке, не связанной с занятостью.
     */
    private function tryAcquire($handle, $mode = LOCK_EX)
    {
        $wouldBlock = 0;
        if (@flock($handle, $mode | LOCK_NB, $wouldBlock)) return true;
        if ($wouldBlock) return false;
        throw new \RuntimeException('Failed to check/acquire lock: ' . $this->lockFilePath);
    }

    /**
     * Отбрасывает состояние, унаследованное после fork, не снимая lock родителя.
     * LOCK_UN на унаследованном дескрипторе не вызывается.
     */
    private function synchronizeProcess()
    {
        $pid = getmypid();
        if ($pid !== $this->pid) {
            if (is_resource($this->lockHandle)) fclose($this->lockHandle);
            $this->lockHandle = null;
            $this->lockCount = 0;
            $this->lockMode = null;
            $this->pid = $pid;
        }
    }

    /** @return float Монотонное время, если доступно; fallback для PHP 5.6. */
    private function now()
    {
        return function_exists('hrtime') ? hrtime(true) / 1000000000 : microtime(true);
    }

    /**
     * Ограничивает сон оставшимся временем ожидания.
     * @param float $deadline
     * @param int $interval Микросекунды.
     * @return bool false, если срок уже истёк.
     */
    private function pauseUntil($deadline, $interval)
    {
        $remaining = $deadline - $this->now();
        if ($remaining <= 0) return false;
        usleep((int)min($interval, max(1, ceil($remaining * 1000000))));
        return true;
    }

    /**
     * Валидирует неотрицательный конечный таймаут.
     * @param int|float $timeout
     * @return float
     * @throws \InvalidArgumentException
     */
    private function validateTimeout($timeout)
    {
        if ((!is_int($timeout) && !is_float($timeout)) || !is_finite((float)$timeout) || $timeout < 0) {
            throw new \InvalidArgumentException('Timeout must be a finite nonnegative number.');
        }
        return (float)$timeout;
    }

    /** Запрещает копирование объекта, удерживающего общий дескриптор. */
    private function __clone() {}

    /** Запрещает сериализацию владения блокировкой. @throws \RuntimeException */
    public function __sleep()
    {
        throw new \RuntimeException('Lock objects cannot be serialized.');
    }

    /** Освобождает дескриптор без исключений; не снимает lock родителя после fork. */
    public function __destruct()
    {
        if (is_resource($this->lockHandle)) fclose($this->lockHandle);
    }
}
