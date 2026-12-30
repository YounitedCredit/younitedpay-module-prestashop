<?php
/**
 * Copyright since 2022 Younited Credit
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to tech@202-ecommerce.com so we can send you a copy immediately.
 *
 * @author	 202 ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 Younited Credit
 * @license   https://opensource.org/licenses/AFL-3.0  Academic Free License (AFL 3.0)
 */

namespace YounitedpayAddon\Logger;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Exception;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PrestaShopLogger;
use Younitedpay;
use YounitedPaySDK\Model\Error as Errorv1;
use YounitedPaySDK\Model\NewAPI\Error;

class ApiLogger
{
    public $logname;

    /** 20 MB per daily file: over it, nothing more is written that day (SEC-19) */
    const MAX_LOG_FILE_SIZE = 20000000;

    /** Keys whose value is personal data (name, contact, birth date, address, basket item names) */
    const PII_KEY_PATTERN = '/name|mail|phone|birth|street|address|city|postal|zip/i';

    /** Keys whose value is hashed instead of masked, so that support can still match a customer */
    const PII_HASHED_KEY_PATTERN = '/mail|phone/i';

    private static $instance = null;

    private $stream;

    public $module;

    private $isUnitTest;

    private $fileLoggerActivated = false;

    /** @var bool Full offers responses, only from the back-office option (SEC-04) */
    private $fullOffersLogs = false;

    /**
     * @var Logger
     */
    private $logger;

    final protected function __construct($isUnitTest = false)
    {
        $this->module = \Module::getInstanceByName('younitedpay');
        $this->isUnitTest = $isUnitTest;
        $date = date('Ymd');
        $hashOfDay = md5(_COOKIE_KEY_ . $date);
        $this->logname = $this->module->name . '-' . $date . '-' . $hashOfDay . '.log';
        if ($isUnitTest === false) {
            $this->fileLoggerActivated = (bool) \Configuration::get(Younitedpay::IS_FILE_LOGGER_ACTIVE);
            $this->fullOffersLogs = (bool) \Configuration::get(Younitedpay::FULL_OFFERS_LOGS);
            $this->build();
        }
    }

    protected function __clone()
    {
    }

    public function __wakeup()
    {
        throw new \Exception('Cannot unserialize a singleton.');
    }

    /**
     * Log files live outside the module (web) directory, in PrestaShop's var/logs
     *
     * @return string
     */
    public static function getLogDir()
    {
        return _PS_ROOT_DIR_ . '/var/logs/younitedpay/';
    }

    /**
     * Log file a back-office viewer may read: the exact name written by this logger (month directory + file name),
     * confined to getLogDir() with realpath (SEC-25)
     *
     * @param mixed $fileName Requested file, relative to getLogDir() (e.g. 202611/younitedpay-20261120-<md5>.log)
     * @param string $moduleName
     *
     * @return string|false Absolute path, false when the name is not allowed or the file does not exist
     */
    public static function getReadableLogFile($fileName, $moduleName = 'younitedpay')
    {
        if (is_string($fileName) === false
            || preg_match('#^\d{6}/' . preg_quote($moduleName, '#') . '-\d{8}-[0-9a-f]{32}\.log$#D', $fileName) !== 1
        ) {
            return false;
        }

        $logDir = realpath(self::getLogDir());
        $realFile = realpath(self::getLogDir() . $fileName);
        if ($logDir === false || $realFile === false || strpos($realFile, $logDir . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }

        return $realFile;
    }

    protected function build()
    {
        $logDir = self::getLogDir() . date('Ym');
        $this->createLogDir($logDir);

        $this->moveLegacyLogs();

        $logFile = $logDir . '/' . $this->logname;
        if (file_exists($logFile) && filesize($logFile) > self::MAX_LOG_FILE_SIZE) {
            // Daily file full: stop writing until tomorrow, and keep what was written (no deletion)
            $this->fileLoggerActivated = false;
        }

        // Retention is applied every time the logger is built, not only on the first log of the day
        try {
            $this->deleteLogFilesOld();
        } catch (\Exception $ex) {
            PrestaShopLogger::addLog('Younited Pay - error while deleting old logs: ' . $ex->getMessage());
        }

        if ($this->fileLoggerActivated === false) {
            return true;
        }
        $this->stream = fopen($logFile, 'a+');
        $this->logger = new Logger($this->module->name, [new StreamHandler($this->stream)]);
    }

    public function log($object, $data, $type = 'Error', $isObject = false)
    {
        if ($this->fileLoggerActivated === false || $this->isUnitTest === true) {
            return true;
        }

        try {
            $this->logData($object, $data, $type, $isObject);

            return true;
        } catch (Exception $ex) {
            $fileException = $ex->getFile() . ' - L.' . $ex->getLine();
            PrestaShopLogger::addLog('Exception on logging files :' . $ex->getMessage() . ' on file: ' . $fileException);
        }

        return true;
    }

    /**
     * Mask personal data before it is written: values of keys matching PII_KEY_PATTERN are replaced,
     * e-mail and phone by a keyed hash (same customer = same hash), the others by '***'
     *
     * @param mixed $data
     *
     * @return mixed
     */
    public static function redact($data)
    {
        if (is_object($data) === true) {
            $data = json_decode(json_encode($data), true);
        }

        if (is_array($data) === false) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_array($value) === true || is_object($value) === true) {
                $data[$key] = self::redact($value);
                continue;
            }

            if (is_string($key) === false || $value === null || $value === '' || preg_match(self::PII_KEY_PATTERN, $key) !== 1) {
                continue;
            }

            if (preg_match(self::PII_HASHED_KEY_PATTERN, $key) === 1) {
                $data[$key] = 'hash:' . substr(hash_hmac('sha256', strtolower(trim((string) $value)), _COOKIE_KEY_), 0, 12);
            } else {
                $data[$key] = '***';
            }
        }

        return $data;
    }

    /**
     * Month directory of the logs, with the same index.php / .htaccess protections as before
     *
     * @param string $logDir
     */
    protected function createLogDir($logDir)
    {
        if (is_dir($logDir) === true) {
            return;
        }
        @mkdir($logDir, 0755, true);
        @copy(_PS_MODULE_DIR_ . $this->module->name . '/index.php', $logDir . '/index.php');
        @copy(_PS_MODULE_DIR_ . $this->module->name . '/logs/.htaccess', $logDir . '/.htaccess');
    }

    /**
     * Log files written by previous versions in the module directory (web root) are moved to getLogDir() (SEC-19)
     */
    protected function moveLegacyLogs()
    {
        $legacyDir = _PS_MODULE_DIR_ . $this->module->name . '/logs/';
        if (is_dir($legacyDir) === false) {
            return;
        }

        foreach (glob($legacyDir . '*/*.log') ?: [] as $legacyFile) {
            $targetDir = self::getLogDir() . basename(dirname($legacyFile));
            $this->createLogDir($targetDir);
            if (@rename($legacyFile, $targetDir . '/' . basename($legacyFile)) === false) {
                @unlink($legacyFile);
            }
        }

        foreach (glob($legacyDir . '*', GLOB_ONLYDIR) ?: [] as $legacyMonthDir) {
            @unlink($legacyMonthDir . '/index.php');
            @unlink($legacyMonthDir . '/.htaccess');
            @rmdir($legacyMonthDir);
        }
    }

    private function getClass($object)
    {
        return str_replace('ModuleFrontController', '', (new \ReflectionClass($object))->getShortName());
    }

    public static function getInstance($isUnitTest = false)
    {
        if (empty(self::$instance)) {
            self::$instance = new static($isUnitTest);
        }

        return self::$instance;
    }

    public function __destruct()
    {
        if ($this->isUnitTest === false && $this->fileLoggerActivated !== false) {
            fclose($this->stream);
        }
    }

    private function logData($object, $data, $type = 'Error', $isObject = false)
    {
        $logData = $data;
        if ($isObject === true && substr($type, 0, 7) !== 'Request' && substr($type, 0, 8) !== 'Response') {
            $logData = json_encode(self::redact($data));
        }

        if (substr($type, 0, 8) === 'Response') {
            $response = $data->getModel();
            $typeResponseOffers = ['GetPaymentOptionsRequest', 'GetOffersRequest', 'BestPriceRequest'];
            $typeResponse = str_replace('Response', '', $type);
            if (in_array($typeResponse, $typeResponseOffers) === true && $this->fullOffersLogs === false) {
                if ($response instanceof Error || $response instanceof Errorv1) {
                    $this->logger->info($this->getClass($object) . ' - Response Data error: ' . json_encode(self::redact($response)));
                } else {
                    try {
                        $count = count(json_decode(json_encode($response), true));
                    } catch (Exception $ex) {
                        $count = 'Error count';
                    }
                    $this->logger->info($this->getClass($object) . ' - Response offers count: ' . $count);
                }
            } else {
                $this->logger->info($this->getClass($object) . ' - Response Data: ' . json_encode(self::redact($response)));
            }
            $headers = $data->getHeaders() !== null ? $data->getHeaders() : [];
            $logData = \json_encode([
                'x-azure-ref' => isset($headers['x-azure-ref']) ? $headers['x-azure-ref'] : 'missing',
                'Request-Context' => isset($headers['Request-Context']) ? $headers['Request-Context'] : 'missing',
                'statusCode' => isset($headers['statusCode']) ? $headers['statusCode'] : 'missing',
            ]);
        }

        if (substr($type, 0, 7) === 'Request') {
            /** @var \YounitedPaySDK\Request\AbstractRequest $data */
            $method = (string) $data->getMethod();
            $logData = 'Request ' . ($method !== '' ? $method : 'GET') . ' to ' . $data->getUri();
        }
        $this->logger->info($this->getClass($object) . ' - ' . $type . ' - Data: ' . $logData);
    }

    /**
     * Delete log files older than days specified (default = 60 days)
     *
     * @param int $deleteFromDays Number of days to delete - 0 = all days
     */
    public function deleteLogFilesOld($deleteFromDays = 60)
    {
        $deleteFromDays = (int) $deleteFromDays;
        $logDir = self::getLogDir();
        $currentMonthDir = $logDir . date('Ym');
        if (is_dir($logDir) === false) {
            return;
        }
        $previousLogDirs = scandir($logDir);
        $origin = new \DateTimeImmutable('now');
        foreach ($previousLogDirs as $oneLogFolder) {
            if (in_array($oneLogFolder, ['.', '..']) === true || is_dir($logDir . $oneLogFolder) === false) {
                continue;
            }
            $filesWereDeleted = false;
            $logFiles = scandir($logDir . $oneLogFolder);
            foreach ($logFiles as $oneFileLog) {
                if (in_array($oneFileLog, ['.', '..', '.htaccess', 'index.php']) === true) {
                    continue;
                }
                $fileNameExploded = explode('-', str_replace('.log', '', $oneFileLog));
                $dateFile = \sprintf(
                    '%s-%s-%s',
                    substr($fileNameExploded[1], 0, 4),
                    substr($fileNameExploded[1], 4, 2),
                    substr($fileNameExploded[1], 6, 2)
                );
                if (count($fileNameExploded) !== 3 || \mb_strlen($fileNameExploded[1]) !== 8) {
                    continue;
                }
                $target = new \DateTimeImmutable($dateFile);
                $interval = $origin->diff($target);
                if ((int) $interval->format('%a') >= $deleteFromDays) {
                    $filesWereDeleted = true;
                    @unlink($logDir . $oneLogFolder . '/' . $oneFileLog);
                }
            }
            if ($filesWereDeleted === false) {
                if (count($logFiles) <= 3) {
                    foreach ($logFiles as $oneFileLog) {
                        if (in_array($oneFileLog, ['.', '..']) === true) {
                            continue;
                        }
                        @unlink($logDir . $oneLogFolder . '/' . $oneFileLog);
                    }
                    if ($logDir . $oneLogFolder !== $currentMonthDir) {
                        @rmdir($logDir . $oneLogFolder);
                    }
                }
            }
        }
        foreach ($previousLogDirs as $oneLogFolder) {
            if (in_array($oneLogFolder, ['.', '..', date('Ym')]) === true || is_dir($logDir . $oneLogFolder) === false) {
                continue;
            }
            if ($oneLogFolder === $currentMonthDir) {
                continue;
            }
            $filesWereDeleted = false;
            $logFiles = scandir($logDir . $oneLogFolder);
            if (count($logFiles) <= 3) {
                foreach ($logFiles as $oneFileLog) {
                    if (in_array($oneFileLog, ['.', '..']) === true) {
                        continue;
                    }
                    @unlink($logDir . $oneLogFolder . '/' . $oneFileLog);
                }
                @rmdir($logDir . $oneLogFolder);
            }
        }
    }
}
