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

use Tools;

class ToolsYounited
{
    public static function hash($string)
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
            return Tools::encrypt($string);
        }

        return Tools::hash($string);
    }

    /**
     * URL of the current webhook request as signed by Younited: shop domain and protocol configured in
     * PrestaShop + request URI. The Host header is client-controlled and $_SERVER['HTTPS'] is wrong behind
     * a TLS-terminating proxy (SEC-10).
     *
     * @param \Shop $shop
     *
     * @return string
     */
    public static function getWebhookSignedUrl(\Shop $shop)
    {
        $isSsl = (bool) \Configuration::get('PS_SSL_ENABLED');
        $domain = $isSsl === true ? $shop->domain_ssl : $shop->domain;
        $requestUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';

        return ($isSsl === true ? 'https://' : 'http://') . $domain . $requestUri;
    }

    /**
     * Value of the query string only. Webhook signatures cover the URL, not a form body: Tools::getValue()
     * reads $_POST first, so a replayed signed request could get another value in a multipart body (SEC-36)
     *
     * @param string $name
     * @param mixed $default
     *
     * @return mixed
     */
    public static function getQueryValue($name, $default = false)
    {
        return isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : $default;
    }

    /**
     * Country code of a request, accepted only from Younitedpay::AVAILABLE_COUNTRIES
     *
     * @param mixed $countryCode
     *
     * @return string|null Upper-case ISO code, null when not allowed
     */
    public static function getAllowedCountryCode($countryCode)
    {
        if (is_string($countryCode) === false) {
            return null;
        }

        $countryCode = strtoupper($countryCode);

        return in_array($countryCode, \Younitedpay::AVAILABLE_COUNTRIES, true) === true ? $countryCode : null;
    }

    public static function formatPrice($price)
    {
        return str_replace('.00', '', number_format(round($price, 2), 2, '.', ''));
    }
}
