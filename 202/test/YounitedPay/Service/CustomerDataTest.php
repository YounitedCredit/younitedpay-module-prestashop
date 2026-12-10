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

namespace YounitedpayAddon\Service;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../bootstrap.php';
require_once _PS_MODULE_DIR_ . 'younitedpay/younitedpay.php';

/**
 * SEC-21: data sent to the lender is accurate: gender from the PrestaShop gender type, address lines cut in
 * characters (UTF-8), mobile number validated for the country of the address.
 */
class CustomerDataTest extends TestCase
{
    public function testGenderComesFromTheGenderType()
    {
        foreach (\Gender::getGenders() as $gender) {
            $expected = (int) $gender->type === 1 ? 'FEMALE' : 'MALE';
            // IDs come from the database as strings
            $this->assertSame($expected, PaymentService::getGenderCode((string) $gender->id), 'gender ' . $gender->id);
            $this->assertSame($expected, PaymentService::getGenderCode((int) $gender->id), 'gender ' . $gender->id);
        }
    }

    public function testAFemaleGenderExistsInTheShop()
    {
        $female = null;
        foreach (\Gender::getGenders() as $gender) {
            if ((int) $gender->type === 1) {
                $female = $gender;
            }
        }

        $this->assertNotNull($female, 'the default install has a female gender');
        $this->assertSame('FEMALE', PaymentService::getGenderCode((string) $female->id));
    }

    /**
     * @dataProvider unknownGenders
     */
    public function testUnknownGenderIsMale($idGender)
    {
        $this->assertSame('MALE', PaymentService::getGenderCode($idGender));
    }

    public function unknownGenders()
    {
        return [
            'none' => [0],
            'none as string' => ['0'],
            'null' => [null],
            'missing gender' => [999999],
        ];
    }

    public function testLongStreetIsCutInCharacters()
    {
        $street = str_repeat('é', 50);

        list($line1, $line2) = PaymentService::splitStreetLines($street, 'Bât. Ç', 'Étage 3');

        $this->assertSame(PaymentService::ADDRESS_LINE_LENGTH, mb_strlen($line1, 'UTF-8'));
        $this->assertSame(str_repeat('é', PaymentService::ADDRESS_LINE_LENGTH), $line1);
        $this->assertSame(1, preg_match('//u', $line2), 'valid UTF-8');
        $this->assertLessThanOrEqual(PaymentService::ADDRESS_LINE_LENGTH, mb_strlen($line2, 'UTF-8'));
        $this->assertStringStartsWith(str_repeat('é', 12) . ' Bât. Ç', $line2);
        // A byte cut breaks json_encode: the data could not be sent to the API
        $this->assertNotFalse(json_encode([$line1, $line2]));
    }

    public function testShortStreetIsKept()
    {
        list($line1, $line2) = PaymentService::splitStreetLines('12 rue de la Paix', 'Bât. A', '');

        $this->assertSame('12 rue de la Paix', $line1);
        $this->assertSame('Bât. A ', $line2);
    }

    /**
     * @dataProvider cellPhones
     */
    public function testCellPhoneNormalization($phone, $country, $expected)
    {
        $this->assertSame($expected, PaymentService::normalizeCellPhone($phone, $country));
    }

    public function cellPhones()
    {
        return [
            'FR international' => ['+33612345678', 'FR', '+33612345678'],
            'FR national with spaces' => ['06 12 34 56 78', 'FR', '+33612345678'],
            'FR national with dots' => ['07.12.34.56.78', 'fr', '+33712345678'],
            'FR 0033' => ['0033 6 12 34 56 78', 'FR', '+33612345678'],
            'FR landline is not a cell phone' => ['01 23 45 67 89', 'FR', ''],
            'FR too short' => ['06 12 34 56', 'FR', ''],
            'FR number of another country' => ['+39 312 345 6789', 'FR', ''],
            'IT international' => ['+39 312 345 6789', 'IT', '+393123456789'],
            'IT national' => ['312 345 6789', 'IT', '+393123456789'],
            'IT 0039 9 digits' => ['0039 312 345 678', 'IT', '+39312345678'],
            'IT landline is not a cell phone' => ['06 1234 5678', 'IT', ''],
            'IT number of another country' => ['+33612345678', 'IT', ''],
            'country not served' => ['+34612345678', 'ES', ''],
            'empty' => ['', 'FR', ''],
            'null' => [null, 'FR', ''],
            'letters' => ['06 12 AB 56 78', 'FR', ''],
        ];
    }

    public function testMobilePhoneIsPreferredAndCountryComesFromTheAddress()
    {
        $address = new \Address();
        $address->id_country = (int) \Country::getByIso('IT');
        $address->phone = '+39 06 1234 5678';
        $address->phone_mobile = '312 345 6789';

        $service = $this->getMockBuilder(PaymentService::class)->disableOriginalConstructor()->setMethods(null)->getMock();

        $this->assertTrue($service->isInternationalPhone($address));
        $this->assertSame('+393123456789', $this->cellPhoneOf($service));
    }

    public function testNoValidPhoneIsNotAnError()
    {
        $address = new \Address();
        $address->id_country = (int) \Country::getByIso('FR');
        $address->phone = '01 23 45 67 89';
        $address->phone_mobile = '';

        $service = $this->getMockBuilder(PaymentService::class)->disableOriginalConstructor()->setMethods(null)->getMock();

        $this->assertTrue($service->isInternationalPhone($address));
        $this->assertSame('', $this->cellPhoneOf($service));
    }

    private function cellPhoneOf(PaymentService $service)
    {
        $property = new \ReflectionProperty(PaymentService::class, 'cellPhone');
        if (PHP_VERSION_ID < 80100) {
            // Needed before PHP 8.1 only (deprecated since 8.5)
            $property->setAccessible(true);
        }

        return $property->getValue($service);
    }
}
