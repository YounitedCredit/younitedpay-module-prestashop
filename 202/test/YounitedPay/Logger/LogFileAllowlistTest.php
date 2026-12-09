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

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-25: the back-office log viewer only reads a file named like the logger writes it, inside the log directory
 * (allowlist on the exact name + realpath confinement), never a path built from a blacklist
 */
class LogFileAllowlistTest extends TestCase
{
    /** @var string Relative name of the log file created by the test */
    private $fileName;

    /** @var bool */
    private $createdMonthDirectory = false;

    protected function setUp(): void
    {
        $month = '209901';
        $this->fileName = $month . '/younitedpay-20990101-' . md5('log-file-allowlist-test') . '.log';
        $monthDirectory = ApiLogger::getLogDir() . $month;
        if (is_dir($monthDirectory) === false) {
            mkdir($monthDirectory, 0755, true);
            $this->createdMonthDirectory = true;
        }
        file_put_contents(ApiLogger::getLogDir() . $this->fileName, 'log line');
    }

    protected function tearDown(): void
    {
        @unlink(ApiLogger::getLogDir() . $this->fileName);
        if ($this->createdMonthDirectory === true) {
            @rmdir(dirname(ApiLogger::getLogDir() . $this->fileName));
        }
    }

    public function testLogFileOfTheLoggerIsReadable()
    {
        $this->assertSame(realpath(ApiLogger::getLogDir() . $this->fileName), ApiLogger::getReadableLogFile($this->fileName));
    }

    /**
     * @dataProvider refusedNames
     */
    public function testOtherFilesAreRefused($fileName)
    {
        $this->assertFalse(ApiLogger::getReadableLogFile($fileName));
    }

    public function refusedNames()
    {
        $valid = '209901/younitedpay-20990101-' . md5('log-file-allowlist-test') . '.log';

        return [
            'parent directory' => ['../../config/parameters.php'],
            'parent directory with a valid end' => ['../209901/younitedpay-20990101-' . md5('log-file-allowlist-test') . '.log'],
            'windows separator' => ['209901\\..\\..\\app\\config\\parameters.php'],
            'absolute path' => ['/etc/passwd'],
            'stream wrapper' => ['php://filter/resource=/etc/passwd'],
            'trailing new line' => [$valid . "\n"],
            'log is not the extension' => [$valid . '.php'],
            'other module name' => ['209901/othermodule-20990101-' . md5('log-file-allowlist-test') . '.log'],
            'missing file' => ['209901/younitedpay-20990101-' . md5('missing') . '.log'],
            'not a string' => [[$valid]],
            'false' => [false],
        ];
    }
}
