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

namespace YounitedpayAddon\Tests\Controller;

/**
 * Thrown by the test controllers instead of sending the answer and calling exit
 */
class ControllerResponse extends \RuntimeException
{
    /** @var string */
    public $body;

    /** @var int */
    public $httpCode;

    /** @var string|null Reason only written to the logs (refusals) */
    public $reason;

    /**
     * @param string $body
     * @param int $httpCode
     * @param string|null $reason
     */
    public function __construct($body, $httpCode, $reason = null)
    {
        parent::__construct((string) $body);
        $this->body = (string) $body;
        $this->httpCode = (int) $httpCode;
        $this->reason = $reason;
    }
}
