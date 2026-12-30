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

namespace YounitedpayAddon\Utils;

if (!defined('_PS_VERSION_')) {
    exit;
}

use YounitedpayClasslib\Utils\CacheStorage\CacheStorage;
use YounitedpayClasslib\Utils\CacheStorage\Exception\CacheException;

/**
 * Cache of the module (OAuth token, offers, configuration lists)
 *
 * The classlib CacheStorage writes executable PHP files (mode 0777) loaded with include. This class
 * keeps its API but stores JSON data files, readable by the shop user only, and never includes them.
 */
class CacheYounited extends CacheStorage
{
    /** Mode of the cache files: owner read/write, group read, nothing for others */
    const FILE_MODE = 0640;

    /** Mode of the cache directory created by the module */
    const DIRECTORY_MODE = 0750;

    // region Fields

    /**
     * Expired in seconds, null for no expiry
     *
     * @var int|null
     */
    protected $expiry = 3600; // 1h

    /**
     * Data files, not PHP
     *
     * @var string
     */
    protected $extension = '.json';

    /**
     * @throws CacheException
     */
    public function __construct()
    {
        parent::__construct();
        $this->removeLegacyPhpFiles();
    }

    /**
     * @param string $path
     *
     * @throws CacheException
     */
    protected function createCacheDirectory($path)
    {
        if (is_dir($path) === true) {
            return;
        }

        if (@mkdir($path, self::DIRECTORY_MODE) === false && is_dir($path) === false) {
            throw new CacheException(sprintf('Error while creating cache directory : %s', $path));
        }
    }

    /**
     * Save content in cache by key, as JSON, written atomically with restricted permissions
     *
     * @param object|string|array $key
     * @param object|string|array $content
     * @param array $params
     * @param array $optional
     */
    public function set($key, $content, $params = [], $optional = [])
    {
        $data = [
            'expiry' => is_null($this->expiry)
                ? null
                : date('Y-m-d H:i:s', strtotime(sprintf('+%d seconds', $this->expiry))),
            'content' => $content,
        ];
        if (empty($params) === false) {
            $data['params'] = $params;
        }
        if (empty($optional) === false) {
            $data['optional'] = $optional;
        }

        $json = json_encode($data);
        if ($json === false) {
            return;
        }

        $fileName = $this->getKeyFileName($key);
        $tmpFileName = $fileName . uniqid('', true) . '.tmp';
        if (file_put_contents($tmpFileName, $json, LOCK_EX) === false) {
            return;
        }
        // Restrict before the file takes its final name
        @chmod($tmpFileName, self::FILE_MODE);
        if (@rename($tmpFileName, $fileName) === false) {
            @unlink($tmpFileName);
        }
    }

    /**
     * Get cache content from key: the file is read and decoded, never included
     *
     * @param object|string|array $key
     *
     * @return array|false false when there is no (valid) cache
     */
    public function get($key)
    {
        $fileName = $this->getKeyFileName($key);
        if (is_file($fileName) === false) {
            return false;
        }

        $data = json_decode((string) @file_get_contents($fileName), true);

        return is_array($data) === true ? $data : false;
    }

    /**
     * Remove the cache file of a key. CacheStorage::remove() gives a full path to cleanCacheDirectory(), which
     * expects a file name pattern, so it removes nothing
     *
     * @param object|string|array $key
     */
    public function remove($key)
    {
        $fileName = $this->getKeyFileName($key);
        if (is_file($fileName) === true) {
            @unlink($fileName);
        }
    }

    /**
     * The executable PHP cache files written by previous versions (mode 0777) are deleted (SEC-24)
     */
    protected function removeLegacyPhpFiles()
    {
        foreach (glob($this->directory . '*.php') ?: [] as $legacyFile) {
            @unlink($legacyFile);
        }
    }

    /**
     * Check cache is expired
     * Override of ClassLib for 1.7.8.6 bug on product change
     *
     * @param string|array $key
     *
     * @return bool
     */
    public function isExpired($key)
    {
        $cacheData = $this->get($key);

        if (isset($cacheData['expiry']) === false) {
            return true;
        }

        if (is_null($cacheData['expiry'])) {
            return false;
        }

        $currentDateTime = date('Y-m-d H:i:s');
        if ($cacheData['expiry'] < $currentDateTime) {
            return true;
        }

        return false;
    }
}
