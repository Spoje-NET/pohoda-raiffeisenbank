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

use PHPUnit\Framework\TestCase;
use Pohoda\RaiffeisenBank\Statementor;

class StatementNumberTest extends TestCase
{
    public function testYearComesFromStatementPeriod(): void
    {
        self::assertSame('365/2026', Statementor::statementNumberLabel(365, new \DateTime('2026-12-31T23:59:59')));
    }

    public function testNumberIsPadded(): void
    {
        self::assertSame('001/2027', Statementor::statementNumberLabel(1, new \DateTime('2027-01-01T23:59:59')));
    }
}
