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
if (!defined('_PS_VERSION_')) {
    exit;
}
use YounitedpayAddon\Service\ConfigService;
use YounitedpayAddon\Utils\ToolsYounited;

/**
 * TLS self-test of the back office (ConfigService::isTlsActive()): the shop calls itself over HTTPS.
 * It answers "ok" only to the one-time token created by the module; any other request gets the usual
 * page-not-found answer of the shop, so the endpoint reveals nothing (SEC-04)
 */
class YounitedpayTestcurltlsModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        if (ConfigService::consumeTlsProbeToken(ToolsYounited::getQueryValue('token')) !== true) {
            $this->pageNotFound();
        }

        $this->endResponse('ok');
    }

    /**
     * Same answer as an unknown page of the shop (the token is checked in initContent(), after the redirections
     * of init(), so that a redirection does not consume it)
     */
    protected function pageNotFound()
    {
        // FrontController::init() runs once per request: let the page-not-found controller initialize itself
        FrontController::$initialized = false;
        Controller::getController('PageNotFoundController')->run();
        exit;
    }

    /**
     * @param string $message
     */
    protected function endResponse($message)
    {
        if (headers_sent() === false) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        exit($message);
    }
}
