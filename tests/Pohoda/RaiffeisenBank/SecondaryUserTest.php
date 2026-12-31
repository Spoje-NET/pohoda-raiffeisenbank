<?php

declare(strict_types=1);

/**
 * This file is part of the PohodaRaiffeisenbank package
 *
 * https://github.com/Spoje-NET/pohoda-raiffeisenbank
 *
 * (c) Spoje.Net IT s.r.o. <https://spojenet.cz>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Test\Pohoda\RaiffeisenBank;

use Pohoda\RaiffeisenBank\BankClientTester;

/**
 * Switching of the mServer user for movements from a previous year.
 */
class SecondaryUserTest extends \PHPUnit\Framework\TestCase
{
    private BankClientTester $object;

    protected function setUp(): void
    {
        $this->object = new BankClientTester('123456789', ['user' => 'primary', 'password' => 'first']);
        $this->secondary('secondary', 'second');
    }

    protected function tearDown(): void
    {
        $this->secondary('', '');
    }

    /**
     * @covers \Pohoda\RaiffeisenBank\PohodaBankClient::useCredentialsForDate
     */
    public function testPreviousYearUsesSecondaryUserAndSwitchesBack(): void
    {
        $this->object->useCredentialsForDate('2026-12-31T12:00:00', 2027);
        $this->assertAuthorization('secondary', 'second');

        $this->object->useCredentialsForDate('2027-01-02', 2027);
        $this->assertAuthorization('primary', 'first');
    }

    /**
     * @covers \Pohoda\RaiffeisenBank\PohodaBankClient::useCredentialsForDate
     */
    public function testMissingSecondaryUserKeepsPrimary(): void
    {
        $this->secondary('', 'second');
        $this->object->useCredentialsForDate('2026-12-31', 2027);
        $this->assertAuthorization('primary', 'first');
    }

    private function secondary(string $user, string $password): void
    {
        foreach (['POHODA_SECONDARY_USERNAME' => $user, 'POHODA_SECONDARY_PASSWORD' => $password] as $key => $value) {
            putenv($key.'='.$value);
            \Ease\Shared::singleton()->setConfigValue($key, $value);
        }
    }

    private function assertAuthorization(string $user, string $password): void
    {
        $this->assertSame('Basic '.base64_encode($user.':'.$password), $this->object->defaultHttpHeaders['STW-Authorization']);
    }
}
