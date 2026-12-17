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

class SharePointLinkFixerTest extends TestCase
{
    public function testRefusesToRunWithoutPohodaBankIds(): void
    {
        $env = [];

        foreach (['OFFICE365_TENANT', 'OFFICE365_PATH', 'OFFICE365_SITE', 'ACCOUNT_NUMBER', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
            $env[$key] = 'dummy';
        }

        $env['POHODA_BANK_IDS'] = '';

        $process = proc_open(
            [\PHP_BINARY, 'pohoda-sharepoint-link-fixer.php', '-e', 'nonexistent.env'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 3).'/src',
            $env,
        );
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        $this->assertSame(1, proc_close($process), $output);
        $this->assertStringContainsString('POHODA_BANK_IDS is not set', $output);
    }
}
